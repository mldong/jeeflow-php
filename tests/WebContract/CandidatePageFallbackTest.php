<?php

declare(strict_types=1);

namespace Jeeflow\Tests\WebContract;

use Jeeflow\Core\Domain\FlowData;
use Jeeflow\Core\Domain\ProcessTask;
use Jeeflow\Core\Handler\Builtin\DeptLeaderCandidateHandler;
use Jeeflow\Core\Handler\Builtin\FormFieldCandidateHandler;
use Jeeflow\Core\Handler\Builtin\PostCandidateHandler;
use Jeeflow\Core\Handler\Builtin\SameAsAssigneeCandidateHandler;
use Jeeflow\Core\JeeflowEngine;
use Jeeflow\Core\Parser\ModelParser;
use Jeeflow\Core\Repository\InMemoryProcessRepository;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\OrgUserProviderInterface;
use Jeeflow\Core\Spi\PageQuery;
use Jeeflow\Core\Spi\PageResult;
use Jeeflow\Core\Spi\PostUserProviderInterface;
use Jeeflow\Core\Spi\TransactionTemplateInterface;
use Jeeflow\Core\Spi\UserSearchProviderInterface;
use Jeeflow\WebContract\JeeflowFacade;
use PHPUnit\Framework\TestCase;

/** issues/260：candidatePage 的“未配置才回退、配置后为空返回空页”契约。 */
final class CandidatePageFallbackTest extends TestCase
{
    private InMemoryProcessRepository $repo;
    private JeeflowEngine $engine;
    private JeeflowFacade $facade;
    private CandidatePageSearchProvider $search;

    protected function setUp(): void
    {
        ServiceContext::clear();
        $this->repo = new InMemoryProcessRepository();
        $this->engine = new JeeflowEngine($this->repo);
        $this->facade = new JeeflowFacade($this->engine, $this->repo);
        $this->search = new CandidatePageSearchProvider();
        $this->facade->setUserSearchProvider($this->search);
        ServiceContext::put(TransactionTemplateInterface::class, new class implements TransactionTemplateInterface {
            public function required(callable $action): mixed { return $action(); }
        });
    }

    protected function tearDown(): void
    {
        ServiceContext::clear();
        ModelParser::reset();
    }

    public function testUnconfiguredStillFallsBackToUserSearch(): void
    {
        $task = $this->applyTask($this->deployFlow('unconfigured', []));
        $result = $this->candidatePage($task);
        $this->assertSame(0, $result['code'], $result['msg']);
        $this->assertSame(1, $result['data']['recordCount']);
        $this->assertSame(['all-user'], array_column($result['data']['rows'], 'id'));
        $this->assertSame(1, $this->search->searches);
    }

    public function testConfiguredUsersAndMissingRoleReturnEmptyPageWithoutSearch(): void
    {
        ServiceContext::put(OrgUserProviderInterface::class, new CandidatePageOrgProvider());
        $task = $this->applyTask($this->deployFlow('empty-role', [
            'candidateUsers' => '', 'candidateGroups' => 'missing',
        ]));
        $result = $this->candidatePage($task);
        $this->assertSame(0, $result['code'], $result['msg']);
        $this->assertSame(0, $result['data']['recordCount']);
        $this->assertSame([], $result['data']['rows']);
        $this->assertSame(0, $this->search->searches);
    }

    public function testConfiguredPostFailureReturnsEmptyPageWithoutSearch(): void
    {
        ServiceContext::put(PostUserProviderInterface::class, new CandidatePagePostProvider(
            failures: ['BAD' => new \RuntimeException('post failed')]
        ));
        $task = $this->applyTask($this->deployFlow('empty-post', [
            'candidateHandler' => PostCandidateHandler::REGISTRATION_NAME,
            'candidatePosts' => ['BAD', 'missing'],
        ]));
        $result = $this->candidatePage($task);
        $this->assertSame(0, $result['code'], $result['msg']);
        $this->assertSame(0, $result['data']['recordCount']);
        $this->assertSame(0, $this->search->searches);
    }

    public function testConfiguredDeptFailureReturnsEmptyPageWithoutSearch(): void
    {
        ServiceContext::put(OrgUserProviderInterface::class, new CandidatePageOrgProvider(
            failures: ['BAD' => new \Error('dept failed')]
        ));
        $task = $this->applyTask($this->deployFlow('empty-dept', [
            'candidateHandler' => DeptLeaderCandidateHandler::REGISTRATION_NAME,
            'candidateDeptIds' => 'BAD,missing',
        ]));
        $result = $this->candidatePage($task);
        $this->assertSame(0, $result['code'], $result['msg']);
        $this->assertSame(0, $result['data']['recordCount']);
        $this->assertSame(0, $this->search->searches);
    }

    public function testPartialFailureKeepsOtherSourcesAndDeduplicatesInOrder(): void
    {
        ServiceContext::put(PostUserProviderInterface::class, new CandidatePagePostProvider(
            failures: ['BAD' => new \RuntimeException('post failed')]
        ));
        ServiceContext::put(OrgUserProviderInterface::class, new CandidatePageOrgProvider());
        $task = $this->applyTask($this->deployFlow('union', [
            'candidateHandler' => PostCandidateHandler::REGISTRATION_NAME,
            'candidatePosts' => 'BAD,P1',
            'candidateUsers' => 'user1,shared',
            'candidateGroups' => 'R1',
        ]));
        $result = $this->candidatePage($task);
        $this->assertSame(0, $result['code'], $result['msg']);
        $this->assertSame(['post1', 'shared', 'user1', 'role1'], array_column($result['data']['rows'], 'id'));
        $this->assertSame(0, $this->search->searches);
    }

    public function testFormFieldUsesInstanceVariablesAndRequestOverride(): void
    {
        $defineId = $this->deployFlow('form-field', [
            'candidateHandler' => FormFieldCandidateHandler::REGISTRATION_NAME,
        ]);
        $task = $this->applyTask($defineId, FlowData::of(['f_review' => ['u1', 'u2']]));
        $fromInstance = $this->candidatePage($task);
        $this->assertSame(['u1', 'u2'], array_column($fromInstance['data']['rows'], 'id'));

        $fromRequest = $this->candidatePage($task, ['f_review' => ' u3, u4,u3 ']);
        $this->assertSame(['u3', 'u4'], array_column($fromRequest['data']['rows'], 'id'));
        $this->assertSame(0, $this->search->searches);
    }

    public function testSameAsAssigneeIgnoresRequestNextNodeOperator(): void
    {
        $defineId = $this->deployFlow('same-as-assignee', [
            'candidateHandler' => SameAsAssigneeCandidateHandler::REGISTRATION_NAME,
            'assignee' => 'f_manager',
        ]);
        $task = $this->applyTask($defineId, FlowData::of(['f_manager' => 'manager1']));
        $result = $this->candidatePage($task, ['tf_nextNodeOperator' => 'wrong']);
        $this->assertSame(['manager1'], array_column($result['data']['rows'], 'id'));
        $this->assertSame(0, $this->search->searches);
    }

    public function testUnknownConfiguredHandlerReturnsEmptyPageWithoutSearch(): void
    {
        $task = $this->applyTask($this->deployFlow('unknown-handler', [
            'candidateHandler' => 'com.example.UnknownCandidateHandler',
        ]));
        $result = $this->candidatePage($task);
        $this->assertSame(0, $result['code'], $result['msg']);
        $this->assertSame(0, $result['data']['recordCount']);
        $this->assertSame(0, $this->search->searches);
    }

    public function testCandidatePagePenetratesDecisionAndUnionsBothBranches(): void
    {
        $defineId = $this->deployDecisionFlow();
        $task = $this->applyTask($defineId);
        $result = $this->candidatePage($task);
        $this->assertSame(0, $result['code'], $result['msg']);
        $this->assertSame(['left1', 'right1'], array_column($result['data']['rows'], 'id'));
        $this->assertSame(0, $this->search->searches);
    }

    private function deployFlow(string $name, array $targetProperties): string
    {
        $target = [
            'id' => 'review', 'type' => 'snaker:task', 'text' => ['value' => 'review'],
            'properties' => array_merge(['assignee' => '', 'assignmentHandler' => ''], $targetProperties),
        ];
        $result = $this->facade->flow('processDefine/deploy', [
            'content' => json_encode($this->flowDefinition($name, [$target]), JSON_UNESCAPED_UNICODE),
            'operator' => 'user1',
        ]);
        $this->assertSame(0, $result['code'], '部署失败: ' . $result['msg']);
        return $result['data']['processDefineId'];
    }

    private function deployDecisionFlow(): string
    {
        $nodes = [
            ['id' => 'review-left', 'type' => 'snaker:task', 'text' => ['value' => 'left'],
             'properties' => ['candidateUsers' => 'left1']],
            ['id' => 'review-right', 'type' => 'snaker:task', 'text' => ['value' => 'right'],
             'properties' => ['candidateUsers' => 'right1']],
        ];
        $definition = $this->flowDefinition('decision-candidates', $nodes);
        $definition['nodes'][] = [
            'id' => 'decision', 'type' => 'snaker:decision', 'text' => ['value' => 'decision'], 'properties' => [],
        ];
        $definition['edges'] = [
            ['sourceNodeId' => 'start', 'targetNodeId' => 'apply', 'properties' => []],
            ['sourceNodeId' => 'apply', 'targetNodeId' => 'decision', 'properties' => []],
            ['sourceNodeId' => 'decision', 'targetNodeId' => 'review-left', 'properties' => []],
            ['sourceNodeId' => 'decision', 'targetNodeId' => 'review-right', 'properties' => []],
            ['sourceNodeId' => 'review-left', 'targetNodeId' => 'end', 'properties' => []],
            ['sourceNodeId' => 'review-right', 'targetNodeId' => 'end', 'properties' => []],
        ];
        $result = $this->facade->flow('processDefine/deploy', [
            'content' => json_encode($definition, JSON_UNESCAPED_UNICODE), 'operator' => 'user1',
        ]);
        $this->assertSame(0, $result['code'], '部署失败: ' . $result['msg']);
        return $result['data']['processDefineId'];
    }

    private function flowDefinition(string $name, array $targetNodes): array
    {
        return [
            'name' => $name, 'displayName' => $name, 'type' => 'approval',
            'nodes' => array_merge([
                ['id' => 'start', 'type' => 'snaker:start', 'text' => ['value' => '开始'], 'properties' => []],
                ['id' => 'apply', 'type' => 'snaker:task', 'text' => ['value' => 'apply'],
                 'properties' => ['assignee' => 'applicant']],
            ], $targetNodes, [
                ['id' => 'end', 'type' => 'snaker:end', 'text' => ['value' => '结束'], 'properties' => []],
            ]),
            'edges' => [
                ['sourceNodeId' => 'start', 'targetNodeId' => 'apply', 'properties' => []],
                ['sourceNodeId' => 'apply', 'targetNodeId' => $targetNodes[0]['id'], 'properties' => []],
                ['sourceNodeId' => $targetNodes[0]['id'], 'targetNodeId' => 'end', 'properties' => []],
            ],
        ];
    }

    private function applyTask(string $defineId, ?FlowData $args = null): ProcessTask
    {
        $instance = $this->engine->startProcessInstanceById($defineId, 'user1', $args ?? FlowData::create());
        $doing = $this->repo->findDoingTasks((string) $instance->getInstanceId());
        $this->assertCount(1, $doing);
        $this->assertSame('apply', $doing[0]->getTaskName());
        return $doing[0];
    }

    private function candidatePage(ProcessTask $task, array $args = []): array
    {
        return $this->facade->flow('processTask/candidatePage', array_merge([
            'processTaskId' => $task->getTaskId(),
        ], $args));
    }
}

final class CandidatePageSearchProvider implements UserSearchProviderInterface
{
    public int $searches = 0;

    public function page(PageQuery $query): PageResult
    {
        $this->searches++;
        return new PageResult(1, 10, 1, [['id' => 'all-user', 'realName' => '全部用户']]);
    }

    public function findById(string $userId): ?array
    {
        return null;
    }
}

final class CandidatePageOrgProvider implements OrgUserProviderInterface
{
    /** @param array<string, \Throwable> $failures */
    public function __construct(private array $failures = []) {}

    public function findByRole(string $roleCode): array
    {
        return $roleCode === 'R1' ? ['role1', 'shared'] : [];
    }

    public function findDeptLeaders(string $deptId): array
    {
        if (isset($this->failures[$deptId])) throw $this->failures[$deptId];
        return [];
    }

    public function findDeptMainLeaders(string $deptId): array
    {
        if (isset($this->failures[$deptId])) throw $this->failures[$deptId];
        return [];
    }
}

final class CandidatePagePostProvider implements PostUserProviderInterface
{
    /** @param array<string, \Throwable> $failures */
    public function __construct(private array $failures = []) {}

    public function findByPost(string $postCode): array
    {
        if (isset($this->failures[$postCode])) throw $this->failures[$postCode];
        return $postCode === 'P1' ? ['post1', 'shared'] : [];
    }
}
