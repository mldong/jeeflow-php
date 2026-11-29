<?php

declare(strict_types=1);

namespace Jeeflow\Tests\Core;

use Jeeflow\Core\Domain\FlowData;
use Jeeflow\Core\Domain\ProcessInstance;
use Jeeflow\Core\Execution;
use Jeeflow\Core\Handler\AssignmentHandlerRegistry;
use Jeeflow\Core\Handler\Builtin\CandidateSupport;
use Jeeflow\Core\Handler\Builtin\DeptLeaderCandidateHandler;
use Jeeflow\Core\Handler\Builtin\DeptMainLeaderCandidateHandler;
use Jeeflow\Core\Handler\Builtin\FormFieldCandidateHandler;
use Jeeflow\Core\Handler\Builtin\GlobalCandidateHandler;
use Jeeflow\Core\Handler\Builtin\OperatorAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\PostCandidateHandler;
use Jeeflow\Core\Handler\Builtin\SameAsAssigneeCandidateHandler;
use Jeeflow\Core\Handler\CandidateHandlerRegistry;
use Jeeflow\Core\Metadata\HandlerRegistry;
use Jeeflow\Core\Model\ProcessModel;
use Jeeflow\Core\Model\TaskModel;
use Jeeflow\Core\Parser\ModelParser;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\AssignmentHandlerInterface;
use Jeeflow\Core\Spi\BuiltinJsonProvider;
use Jeeflow\Core\Spi\CandidateHandlerInterface;
use Jeeflow\Core\Spi\JsonProviderInterface;
use Jeeflow\Core\Spi\OrgUserProviderInterface;
use Jeeflow\Core\Spi\PostUserProviderInterface;
use PHPUnit\Framework\TestCase;

/** issues/260：六枚内置候选人处理类、上下文兼容、元数据／运行时一致性。 */
final class CandidateHandlerTest extends TestCase
{
    private CandidateTestOrgProvider $org;
    private CandidateTestPostProvider $post;

    protected function setUp(): void
    {
        ServiceContext::clear();
        ServiceContext::put(JsonProviderInterface::class, new BuiltinJsonProvider());
        $this->org = new CandidateTestOrgProvider();
        $this->post = new CandidateTestPostProvider();
        ServiceContext::put(OrgUserProviderInterface::class, $this->org);
        ServiceContext::put(PostUserProviderInterface::class, $this->post);
    }

    protected function tearDown(): void
    {
        ServiceContext::clear();
        ModelParser::reset();
    }

    public function testGlobalMergesUsersAndRolesWithFailureIsolation(): void
    {
        ServiceContext::put(OrgUserProviderInterface::class, new CandidateTestOrgProvider(
            roleFailures: ['R2' => new \RuntimeException('role failed')]
        ));
        $task = $this->task(['candidateUsers' => ' user1, user2,user1,0 ', 'candidateGroups' => 'R1,R2,R1']);
        $this->assertSame(['user1', 'user2', '0', 'role1', 'role2'], (new GlobalCandidateHandler())->handle($task));
    }

    public function testGlobalMissingProviderKeepsUsersAndZeroIsLegal(): void
    {
        ServiceContext::remove(OrgUserProviderInterface::class);
        $this->assertSame(['0'], (new GlobalCandidateHandler())->handle($this->task(['candidateUsers' => 0])));
        $this->assertSame([], (new GlobalCandidateHandler())->handle($this->task(['candidateGroups' => 'R1'])));
    }

    public function testPostMergesMultiplePostsAndSkipsSingleFailure(): void
    {
        ServiceContext::put(PostUserProviderInterface::class, new CandidateTestPostProvider(
            failures: ['BAD' => new \Error('post failed')]
        ));
        $provider = ServiceContext::find(PostUserProviderInterface::class);
        $this->assertInstanceOf(CandidateTestPostProvider::class, $provider);
        $task = $this->task(['candidatePosts' => ' P1, P2, BAD, P1,0 ']);
        $this->assertSame(['post1', 'post2', 'post3', 'zeroUser'], (new PostCandidateHandler())->handle($task));
        $this->assertSame(['P1', 'P2', 'BAD', '0'], $provider->calls);
    }

    public function testPostArrayAndTraversableDoNotSplitElementsAgain(): void
    {
        $task = $this->task(['candidatePosts' => ['P1,P2', 'P3']]);
        $this->assertSame(['post3'], (new PostCandidateHandler())->handle($task));
        $this->assertSame(['P1,P2', 'P3'], $this->post->calls);

        $this->post->calls = [];
        $task = $this->task(['candidatePosts' => new \ArrayIterator(['P1', 'P2'])]);
        $this->assertSame(['post1', 'post2', 'post3'], (new PostCandidateHandler())->handle($task));
    }

    public function testPostEmptyAndMissingProviderAreEmpty(): void
    {
        $this->assertSame([], (new PostCandidateHandler())->handle($this->task(['candidatePosts' => ' , '])));
        ServiceContext::remove(PostUserProviderInterface::class);
        $this->assertSame([], (new PostCandidateHandler())->handle($this->task(['candidatePosts' => 'P1'])));
    }

    public function testDeptHandlersRespectLeaderTypeAndSkipSingleFailure(): void
    {
        ServiceContext::put(OrgUserProviderInterface::class, new CandidateTestOrgProvider(
            deptFailures: ['BAD' => new \RuntimeException('dept failed')]
        ));
        $provider = ServiceContext::find(OrgUserProviderInterface::class);
        $this->assertInstanceOf(CandidateTestOrgProvider::class, $provider);
        $task = $this->task(['candidateDeptIds' => ['D1', 'D2', 'BAD', 'D1', 0]]);
        $this->assertSame(
            ['leader1', 'leader2', 'leader3', 'zeroLeader'],
            (new DeptLeaderCandidateHandler())->handle($task)
        );
        $this->assertSame(
            ['boss1', 'boss2', 'boss3', 'zeroBoss'],
            (new DeptMainLeaderCandidateHandler())->handle($task)
        );
        $this->assertSame(['D1', 'D2', 'BAD', '0'], $provider->deptCalls);
        $this->assertSame(['D1', 'D2', 'BAD', '0'], $provider->mainDeptCalls);
    }

    public function testDeptEmptyAndMissingProviderAreEmpty(): void
    {
        $this->assertSame([], (new DeptLeaderCandidateHandler())->handle($this->task(['candidateDeptIds' => []])));
        ServiceContext::remove(OrgUserProviderInterface::class);
        $this->assertSame([], (new DeptMainLeaderCandidateHandler())->handle($this->task(['candidateDeptIds' => 'D1'])));
    }

    public function testSameAsAssigneeUsesFixedVariableAndApplicantButIgnoresNextNodeOperator(): void
    {
        $task = $this->task(['candidateUsers' => 'must-not-be-used'], 'review');
        $task->setAssignee('applicant, f_manager, leader');
        $args = FlowData::of(['f_manager' => ['u1', 'u2', 'u1']]);
        $args->set('tf_nextNodeOperator', 'wrong');
        $execution = $this->execution($args);
        $this->assertSame(
            ['applicant1', 'u1', 'u2', 'leader'],
            (new SameAsAssigneeCandidateHandler())->handle($task, $execution)
        );
    }

    public function testSameAsAssigneeFallsBackToAssignmentHandlerAndRestoresNode(): void
    {
        $registry = new AssignmentHandlerRegistry();
        $registry->register('custom.assign', new class implements AssignmentHandlerInterface {
            public function assign(Execution $execution): ?string { return 'assigned1,assigned2'; }
        });
        ServiceContext::put(AssignmentHandlerRegistry::class, $registry);
        $task = $this->task([], 'review');
        $task->setAssignmentHandler('custom.assign');
        $execution = $this->execution(FlowData::of(['tf_nextNodeOperator' => 'wrong']));
        $previous = $this->task([], 'previous');
        $execution->setNodeModel($previous);

        $this->assertSame(['assigned1', 'assigned2'], (new SameAsAssigneeCandidateHandler())->handle($task, $execution));
        $this->assertSame($previous, $execution->getNodeModel());
    }

    public function testSameAsAssigneeUsesBuiltinOperatorHandler(): void
    {
        ServiceContext::put(AssignmentHandlerRegistry::class, new AssignmentHandlerRegistry());
        $task = $this->task([], 'review');
        $task->setAssignmentHandler(OperatorAssignmentHandler::REGISTRATION_NAME);
        $execution = $this->execution(FlowData::of(['tf_nextNodeOperator' => 'wrong']));
        $this->assertSame(['applicant1'], (new SameAsAssigneeCandidateHandler())->handle($task, $execution));
    }

    public function testSameAsAssigneeEmptyAndFailureAreEmpty(): void
    {
        $handler = new SameAsAssigneeCandidateHandler();
        $this->assertSame([], $handler->handle($this->task()));
        $this->assertSame([], $handler->handle($this->task(), null));
        $this->assertSame([], $handler->handle($this->task(), $this->execution(FlowData::create())));

        $registry = new AssignmentHandlerRegistry();
        $registry->register('custom.fail', new class implements AssignmentHandlerInterface {
            public function assign(Execution $execution): ?string { throw new \RuntimeException('failed'); }
        });
        ServiceContext::put(AssignmentHandlerRegistry::class, $registry);
        $task = $this->task();
        $task->setAssignmentHandler('custom.fail');
        $this->assertSame([], $handler->handle($task, $this->execution(FlowData::create())));
    }

    public function testFormFieldFourTierLookupAndPriority(): void
    {
        $handler = new FormFieldCandidateHandler();
        $task = $this->task([], 'task_01');
        $this->assertSame(['u1', 'u2'], $handler->handle($task, $this->execution(FlowData::of([
            'f_task_01' => 'u1,u2', 'task_01' => 'wrong', 'f_task' => 'wrong2', 'task' => 'wrong3',
        ]))));
        $this->assertSame(['u3'], $handler->handle($task, $this->execution(FlowData::of([
            'task_01' => 'u3', 'f_task' => 'wrong2',
        ]))));
        $this->assertSame(['u4'], $handler->handle($this->task([], 'a_b_01'), $this->execution(FlowData::of([
            'f_a_b' => 'u4', 'a_b' => 'wrong', 'f_a' => 'wrong2',
        ]))));

        $hashTask = $this->task([], 'a#b#approver');
        $this->assertSame(['u5'], $handler->handle($hashTask, $this->execution(FlowData::of([
            'approver' => 'u5', 'f_approver' => 'wrong',
        ]))));
        $this->assertSame(['u6'], $handler->handle($hashTask, $this->execution(FlowData::of([
            'f_approver' => 'u6',
        ]))));
    }

    public function testFormFieldNullStopsFallbackAndMissingIsEmpty(): void
    {
        $handler = new FormFieldCandidateHandler();
        $task = $this->task([], 'review');
        $this->assertSame([], $handler->handle($task, $this->execution(FlowData::of([
            'f_review' => null, 'review' => 'must-not-fallback',
        ]))));
        $this->assertSame([], $handler->handle($task, $this->execution(FlowData::create())));
    }

    public function testFormFieldArraysAreNotSplitAgainAndZeroIsLegal(): void
    {
        $task = $this->task([], 'review');
        $this->assertSame(
            ['u1,u2', 'u3', '0'],
            (new FormFieldCandidateHandler())->handle($task, $this->execution(FlowData::of([
                'f_review' => [' u1,u2 ', 'u3', 0, 'u1,u2', '', null],
            ])))
        );
    }

    public function testProcessModelUnionsConfiguredHandlerAndDefaultSources(): void
    {
        $task = $this->task([
            'candidateHandler' => PostCandidateHandler::REGISTRATION_NAME,
            'candidateUsers' => 'user1,shared',
            'candidateGroups' => 'R1',
            'candidatePosts' => 'P1',
        ]);
        $this->assertSame(
            ['post1', 'post2', 'user1', 'shared', 'role1', 'role2'],
            (new ProcessModel())->getCandidates($task, $this->execution(FlowData::create()))
        );
    }

    public function testLegacyHandlerAndGlobalHandlerRemainCompatible(): void
    {
        $registry = new CandidateHandlerRegistry();
        $registry->registerGlobal(new class implements CandidateHandlerInterface {
            public function handle(TaskModel $taskModel): array { return func_num_args() === 1 ? ['global1', 'shared'] : ['wrong']; }
        });
        $registry->register('custom.candidate', new class implements CandidateHandlerInterface {
            public function handle(TaskModel $taskModel): array { return func_num_args() === 1 ? ['node1', 'shared'] : ['wrong']; }
        });
        ServiceContext::put(CandidateHandlerRegistry::class, $registry);
        $task = $this->task(['candidateHandler' => 'custom.candidate', 'candidateUsers' => 'shared,user1']);
        $this->assertSame(
            ['global1', 'shared', 'node1', 'user1'],
            (new ProcessModel())->getCandidates($task, $this->execution(FlowData::create()))
        );
    }

    public function testCandidateHandlerFailureDoesNotDiscardDefaultUsers(): void
    {
        $registry = new CandidateHandlerRegistry();
        $registry->register('custom.fail', new class implements CandidateHandlerInterface {
            public function handle(TaskModel $taskModel): array { throw new \RuntimeException('failed'); }
        });
        ServiceContext::put(CandidateHandlerRegistry::class, $registry);
        $task = $this->task(['candidateHandler' => 'custom.fail', 'candidateUsers' => 'user1']);
        $this->assertSame(['user1'], (new ProcessModel())->getCandidates($task, $this->execution(FlowData::create())));
    }

    public function testMetadataAndRuntimeShareSixJavaNames(): void
    {
        $expected = [
            'com.mldong.jeeflow.interceptor.impl.GlobalCandidateHandler' => ['指定用户和角色候选人', -9999],
            'com.mldong.jeeflow.interceptor.impl.PostCandidateHandler' => ['指定岗位候选人', 120],
            'com.mldong.jeeflow.interceptor.impl.DeptLeaderCandidateHandler' => ['指定部门负责人候选人', 130],
            'com.mldong.jeeflow.interceptor.impl.DeptMainLeaderCandidateHandler' => ['指定部门分管领导候选人', 140],
            'com.mldong.jeeflow.interceptor.impl.SameAsAssigneeCandidateHandler' => ['与下一节点办理人一致候选人', 150],
            'com.mldong.jeeflow.interceptor.impl.FormFieldCandidateHandler' => ['表单字段候选人', 160],
        ];
        $metas = (new HandlerRegistry())->listHandlers('CandidateHandler');
        $this->assertSame(array_keys($expected), array_map(fn($meta) => $meta->className, $metas));
        foreach ($metas as $meta) {
            $this->assertSame($expected[$meta->className][0], $meta->displayName);
            $this->assertSame($expected[$meta->className][1], $meta->order);
        }

        $runtime = new CandidateHandlerRegistry();
        $this->assertSame(array_keys($expected), $runtime->listHandlers());
        foreach ($runtime->listHandlers() as $name) {
            $handler = $runtime->resolve($name);
            $this->assertInstanceOf(CandidateHandlerInterface::class, $handler);
            $this->assertIsArray($handler->handle($this->task(), $this->execution(FlowData::create())));
        }
    }

    public function testCandidateSourceDetectionDistinguishesUnconfiguredAndConfiguredEmpty(): void
    {
        $this->assertFalse(CandidateSupport::hasCandidateSource($this->task()));
        $this->assertFalse(CandidateSupport::hasCandidateSource($this->task(['candidatePosts' => []])));
        foreach ([
            ['candidateUsers' => '0'],
            ['candidateGroups' => 'missing'],
            ['candidatePosts' => 'missing'],
            ['candidateDeptIds' => [0]],
            ['candidateHandler' => 'unknown.Handler'],
        ] as $ext) {
            $this->assertTrue(CandidateSupport::hasCandidateSource($this->task($ext)), json_encode($ext));
        }
    }

    public function testTaskParserPreservesPostArrayAndDeptIds(): void
    {
        $json = json_encode([
            'name' => 'candidate-parse', 'displayName' => 'candidate', 'type' => 'approval',
            'nodes' => [
                ['id' => 'start', 'type' => 'snaker:start', 'text' => ['value' => '开始'], 'properties' => []],
                ['id' => 'review', 'type' => 'snaker:task', 'text' => ['value' => 'review'], 'properties' => [
                    'candidatePosts' => ['P1', 'P2'], 'candidateDeptIds' => 'D1,D2',
                ]],
                ['id' => 'end', 'type' => 'snaker:end', 'text' => ['value' => '结束'], 'properties' => []],
            ],
            'edges' => [
                ['sourceNodeId' => 'start', 'targetNodeId' => 'review', 'properties' => []],
                ['sourceNodeId' => 'review', 'targetNodeId' => 'end', 'properties' => []],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $model = ModelParser::parse($json);
        $task = $model->getNode('review');
        $this->assertInstanceOf(TaskModel::class, $task);
        $this->assertSame(['P1', 'P2'], $task->getCandidatePosts());
        $this->assertSame('D1,D2', $task->getCandidateDeptIds());
    }

    private function task(array $ext = [], string $name = 'review'): TaskModel
    {
        $task = new TaskModel();
        $task->setName($name);
        $task->getExt()->setAll($ext);
        return $task;
    }

    private function execution(FlowData $args): Execution
    {
        $instance = ProcessInstance::create(['id' => 'candidate-test'], 'applicant1', $args);
        $execution = new Execution();
        $execution->setProcessInstance($instance);
        $execution->setArgs($args);
        $execution->setOperator('operator1');
        return $execution;
    }
}

final class CandidateTestOrgProvider implements OrgUserProviderInterface
{
    /** @var string[] */
    public array $roleCalls = [];
    /** @var string[] */
    public array $deptCalls = [];
    /** @var string[] */
    public array $mainDeptCalls = [];

    /** @param array<string, \Throwable> $roleFailures @param array<string, \Throwable> $deptFailures */
    public function __construct(private array $roleFailures = [], private array $deptFailures = []) {}

    public function findByRole(string $roleCode): array
    {
        $this->roleCalls[] = $roleCode;
        if (isset($this->roleFailures[$roleCode])) throw $this->roleFailures[$roleCode];
        return match ($roleCode) {
            'R1' => ['role1', 'role2'],
            'R2' => ['role2', 'role3'],
            default => [],
        };
    }

    public function findDeptLeaders(string $deptId): array
    {
        $this->deptCalls[] = $deptId;
        if (isset($this->deptFailures[$deptId])) throw $this->deptFailures[$deptId];
        return match ($deptId) {
            'D1' => ['leader1', 'leader2'],
            'D2' => ['leader2', 'leader3'],
            '0' => ['zeroLeader'],
            default => [],
        };
    }

    public function findDeptMainLeaders(string $deptId): array
    {
        $this->mainDeptCalls[] = $deptId;
        if (isset($this->deptFailures[$deptId])) throw $this->deptFailures[$deptId];
        return match ($deptId) {
            'D1' => ['boss1', 'boss2'],
            'D2' => ['boss2', 'boss3'],
            '0' => ['zeroBoss'],
            default => [],
        };
    }
}

final class CandidateTestPostProvider implements PostUserProviderInterface
{
    /** @var string[] */
    public array $calls = [];

    /** @param array<string, \Throwable> $failures */
    public function __construct(private array $failures = []) {}

    public function findByPost(string $postCode): array
    {
        $this->calls[] = $postCode;
        if (isset($this->failures[$postCode])) throw $this->failures[$postCode];
        return match ($postCode) {
            'P1' => ['post1', 'post2'],
            'P2' => ['post2', 'post3'],
            'P3' => ['post3'],
            '0' => ['zeroUser'],
            default => [],
        };
    }
}
