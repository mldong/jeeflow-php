<?php

declare(strict_types=1);

namespace Jeeflow\Tests\Core;

use Jeeflow\Core\Domain\FlowData;
use Jeeflow\Core\Execution;
use Jeeflow\Core\Handler\AssignmentHandlerRegistry;
use Jeeflow\Core\Handler\Builtin\FormFieldAssigneeHandler;
use Jeeflow\Core\Handler\Builtin\FormPostAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\TaskPostAssigneeHandler;
use Jeeflow\Core\JeeflowEngine;
use Jeeflow\Core\Model\TaskModel;
use Jeeflow\Core\Parser\ModelParser;
use Jeeflow\Core\Repository\InMemoryProcessRepository;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\BuiltinJsonProvider;
use Jeeflow\Core\Spi\JsonProviderInterface;
use Jeeflow\Core\Spi\PostUserProviderInterface;
use PHPUnit\Framework\TestCase;

/**
 * issues/259 表单指定 1–N 个岗位。
 *
 * 行为基准＝jeeflow-java FormPostAssignSupport / FormPostAssignmentHandlerTest；
 * 四档字段查找复用 PHP issues/254 的 containsKey 语义，旧 FormField/FormUser/FormDept 不改。
 */
final class FormPostAssignmentHandlerTest extends TestCase
{
    private const FQ_TASK = 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$TaskPostAssigneeHandler';
    private const FQ_FORM = 'com.mldong.jeeflow.interceptor.impl.FormPostAssignmentHandler';

    private const MEMBERS = [
        'postA' => ['userA', 'shared'],
        'postB' => ['userB', 'shared'],
        'postC' => ['userC1', 'userC2'],
        'archive_clerk' => ['archiveUser'],
        '0' => ['zeroUser'],
        '00' => ['doubleZeroUser'],
    ];

    private FormPostProvider $provider;

    protected function setUp(): void
    {
        ServiceContext::clear();
        $this->provider = new FormPostProvider(self::MEMBERS);
        ServiceContext::put(PostUserProviderInterface::class, $this->provider);
    }

    protected function tearDown(): void
    {
        ServiceContext::clear();
        ModelParser::reset();
    }

    // ═══ 四档字段查找（顺序即优先级）══════════════════════════════════════════

    public function testPrefixedFieldWinsOverBareName(): void
    {
        $args = FlowData::of(['f_posts' => 'postA', 'posts' => 'postB']);
        $this->assertSame('userA,shared', $this->formPost('posts', $args));
    }

    public function testBareFieldFallbackAndMiss(): void
    {
        $this->assertSame('userB,shared', $this->formPost('posts', FlowData::of(['posts' => 'postB'])));
        $this->assertNull($this->formPost('posts', FlowData::of(['other' => 'postB'])));
    }

    public function testHashTierUsesLastHashAndPrefersBareField(): void
    {
        $args = FlowData::of(['postCodes' => 'postA', 'f_postCodes' => 'postB']);
        $this->assertSame('userA,shared', $this->formPost('manager#postCodes', $args));
        $this->assertSame('userB,shared', $this->formPost('manager#postCodes', FlowData::of(['f_postCodes' => 'postB'])));
        $this->assertSame('userA,shared', $this->formPost('a#b#postCodes', FlowData::of(['postCodes' => 'postA'])));
    }

    public function testNumberSuffixTierPrefersPrefixedBase(): void
    {
        $args = FlowData::of(['f_posts' => 'postA', 'posts' => 'postB']);
        $this->assertSame('userA,shared', $this->formPost('posts_01', $args));
        $this->assertSame('userA,shared', $this->formPost('posts_01', FlowData::of(['posts' => 'postA'])));
    }

    public function testNumberSuffixTierUsesLazyBaseAndRejectsInvalidShapes(): void
    {
        $args = FlowData::of(['a_b' => 'postA', 'a' => 'postB']);
        $this->assertSame('userA,shared', $this->formPost('a_b_01', $args));
        $this->assertNull($this->formPost('_01', FlowData::of(['f_' => 'postA'])));
        $this->assertNull($this->formPost('posts_01x', FlowData::of(['posts' => 'postA'])));
    }

    public function testExistingNullFieldDoesNotFallBack(): void
    {
        $args = FlowData::of(['f_posts' => null, 'posts' => 'postB']);
        $this->assertNull($this->formPost('posts', $args));
        $this->assertSame([], $this->provider->calls, 'null 键已命中，不得继续查询裸名字段');
    }

    // ═══ 岗位列表解析与合并 ═══════════════════════════════════════════════════

    public function testCommaStringResolvesAllPostsInOrder(): void
    {
        $this->assertSame(
            'userA,shared,userB',
            $this->formPost('posts', FlowData::of(['posts' => ' , postA, ,postB, ']))
        );
        $this->assertSame(['postA', 'postB'], $this->provider->calls);
    }

    public function testArrayResolvesAllPostsInOrder(): void
    {
        $this->assertSame(
            'userA,shared,userB',
            $this->formPost('posts', FlowData::of(['posts' => ['postA', ' postB ', '', null, '  ']]))
        );
        $this->assertSame(['postA', 'postB'], $this->provider->calls);
    }

    public function testTraversableCollectionResolvesAllPostsInOrder(): void
    {
        $this->assertSame(
            'userA,shared,userB',
            $this->formPost('posts', FlowData::of(['posts' => new \ArrayIterator(['postA', 'postB'])]))
        );
    }

    public function testArrayElementIsNotSplitAgain(): void
    {
        $this->assertNull($this->formPost('posts', FlowData::of(['posts' => ['postA,postB']])));
        $this->assertSame(['postA,postB'], $this->provider->calls);
        $this->assertSame(
            'userC1,userC2',
            $this->formPost('posts', FlowData::of(['posts' => ['postA,postB', 'postC']]))
        );
    }

    public function testDuplicatePostsAndUsersAreDeduped(): void
    {
        $this->assertSame(
            'userA,shared,userB',
            $this->formPost('posts', FlowData::of(['posts' => 'postA,postB,postA']))
        );
        $this->assertSame(['postA', 'postB'], $this->provider->calls, '重复岗位只能查询一次');
    }

    public function testZeroPostCodeIsLegalAndDedupeIsStrict(): void
    {
        $this->assertSame('zeroUser', $this->formPost('posts', FlowData::of(['posts' => 0])));
        $this->assertSame('zeroUser', $this->formPost('posts', FlowData::of(['posts' => '0'])));
        $this->assertSame(
            'zeroUser,doubleZeroUser',
            $this->formPost('posts', FlowData::of(['posts' => '0,00,0']))
        );
        $this->assertSame(['0', '0', '0', '00'], $this->provider->calls);
    }

    public function testZeroInsideArrayIsLegal(): void
    {
        $this->assertSame('zeroUser', $this->formPost('posts', FlowData::of(['posts' => [0]])));
        $this->assertSame('zeroUser', $this->formPost('posts', FlowData::of(['posts' => ['0']])));
        $this->assertSame(['0', '0'], $this->provider->calls);
    }

    public function testSpiFailureSkipsPostAndContinues(): void
    {
        ServiceContext::put(PostUserProviderInterface::class, new FormPostProvider(self::MEMBERS, [
            'postA' => new \RuntimeException('lookup failed'),
            'postC' => new \Error('provider error'),
        ]));
        $this->assertSame(
            'userB,shared',
            $this->formPost('posts', FlowData::of(['posts' => 'postA,postB,postC']))
        );
    }

    public function testSpiUserIdsAreTrimmedAndDeduped(): void
    {
        ServiceContext::put(PostUserProviderInterface::class, new FormPostProvider([
            'dirty' => [' userA ', '', null, 'shared', 'userA', 0, '0'],
        ]));
        $this->assertSame(
            'userA,shared,0',
            $this->formPost('posts', FlowData::of(['posts' => 'dirty']))
        );
    }

    // ═══ 失败形状：空结果且不抛 ═══════════════════════════════════════════════

    public function testEmptyAndNullValuesAreEmpty(): void
    {
        $cases = [
            '字段缺失' => FlowData::create(),
            '空串' => FlowData::of(['posts' => '']),
            '纯空白' => FlowData::of(['posts' => '   ']),
            '空数组' => FlowData::of(['posts' => []]),
            '数组全空' => FlowData::of(['posts' => ['', '  ', null]]),
            'null 键' => FlowData::of(['posts' => null]),
        ];
        foreach ($cases as $label => $args) {
            $this->assertNull($this->formPost('posts', $args), $label);
        }
        $this->assertSame([], $this->provider->calls);
    }

    public function testAllPostsWithoutMembersAreEmpty(): void
    {
        $this->assertNull($this->formPost('posts', FlowData::of(['posts' => 'ghost,missing'])));
        $this->assertSame(['ghost', 'missing'], $this->provider->calls);
    }

    public function testMissingProviderIsEmpty(): void
    {
        ServiceContext::remove(PostUserProviderInterface::class);
        $this->assertNull($this->formPost('posts', FlowData::of(['posts' => 'postA'])));
    }

    public function testNoNodeOrEmptyNodeNameIsEmpty(): void
    {
        $args = FlowData::of(['f_' => 'postA']);
        $noNode = new Execution();
        $noNode->setArgs($args);
        $this->assertNull((new FormPostAssignmentHandler())->assign($noNode));
        $this->assertNull($this->formPost('', $args));
    }

    public function testNonScalarValuesAreEmptyWithoutWarnings(): void
    {
        $this->assertNull($this->formPost('posts', FlowData::of(['posts' => new \stdClass()])));
        $this->assertNull($this->formPost('posts', FlowData::of(['posts' => [['postA']]])));
    }

    // ═══ 运行时注册与旧处理类回归 ═════════════════════════════════════════════

    public function testRegistrationNamesResolveToNewClasses(): void
    {
        $registry = new AssignmentHandlerRegistry();
        $this->assertSame(self::FQ_TASK, TaskPostAssigneeHandler::REGISTRATION_NAME);
        $this->assertSame(self::FQ_FORM, FormPostAssignmentHandler::REGISTRATION_NAME);
        $this->assertInstanceOf(TaskPostAssigneeHandler::class, $registry->resolve(self::FQ_TASK));
        $this->assertInstanceOf(FormPostAssignmentHandler::class, $registry->resolve(self::FQ_FORM));
    }

    public function testEngineRoutesTaskPostAndFormPostThroughRegistry(): void
    {
        ServiceContext::put(JsonProviderInterface::class, new BuiltinJsonProvider());
        ServiceContext::put(AssignmentHandlerRegistry::class, new AssignmentHandlerRegistry());
        $repo = new InMemoryProcessRepository();
        $engine = new JeeflowEngine($repo);
        $defineId = 'd-post-assignment';
        $repo->addDefine([
            'id' => $defineId,
            'name' => 'post-assignment',
            'displayName' => '岗位参与者',
            'type' => 'approval',
            'state' => 1,
            'content' => $this->postFlow(),
            'version' => 1,
        ]);

        $instance = $engine->startProcessInstanceById(
            $defineId,
            'user1',
            FlowData::of(['f_postCodes' => 'postA,postB'])
        );
        $apply = $repo->findDoingTasks((string) $instance->getInstanceId());
        $this->assertSame('apply', $apply[0]->getTaskName());
        $this->assertSame(['user1'], $apply[0]->getActorIds());

        $engine->executeProcessTask((string) $apply[0]->getTaskId(), 'user1', FlowData::create()->set('submitType', 1));
        $archive = $repo->findDoingTasks((string) $instance->getInstanceId());
        $this->assertSame('archive_clerk', $archive[0]->getTaskName());
        $this->assertSame(['archiveUser'], $archive[0]->getActorIds(), 'TaskPost 必须经运行时注册表取到');

        $engine->executeProcessTask((string) $archive[0]->getTaskId(), 'archiveUser', FlowData::create()->set('submitType', 1));
        $form = $repo->findDoingTasks((string) $instance->getInstanceId());
        $this->assertSame('manager#postCodes', $form[0]->getTaskName());
        $this->assertSame(['userA', 'shared', 'userB'], $form[0]->getActorIds(), 'FormPost 必须经运行时注册表取到');
    }

    public function testLegacyFormFieldHashLookupIsUnchanged(): void
    {
        $args = FlowData::of(['f_postCodes' => 'postA']);
        $execution = self::executionOf('manager#postCodes', $args);
        $this->assertNull((new FormFieldAssigneeHandler())->assign($execution), '旧 FormField 不认 # 右半 f_ 变体');
        $this->assertSame('userA,shared', (new FormPostAssignmentHandler())->assign($execution));
    }

    // ═══ 夹具 ═════════════════════════════════════════════════════════════════

    private function formPost(?string $nodeKey, FlowData $args): ?string
    {
        return (new FormPostAssignmentHandler())->assign(self::executionOf($nodeKey, $args));
    }

    private static function executionOf(?string $nodeKey, FlowData $args): Execution
    {
        $execution = new Execution();
        $execution->setArgs($args);
        if ($nodeKey !== null) {
            $model = new TaskModel();
            $model->setName($nodeKey);
            $execution->setNodeModel($model);
        }
        return $execution;
    }

    private function postFlow(): string
    {
        $task = static fn(string $id, string $handler, int $y): array => [
            'id' => $id,
            'type' => 'snaker:task',
            'x' => 480,
            'y' => $y,
            'text' => ['value' => $id],
            'properties' => [
                'width' => 120,
                'height' => 80,
                'assignee' => '',
                'taskType' => 0,
                'performType' => 0,
                'assignmentHandler' => $handler,
            ],
        ];
        return json_encode([
            'name' => 'post-assignment',
            'displayName' => '岗位参与者',
            'type' => 'approval',
            'nodes' => [
                ['id' => 'start', 'type' => 'snaker:start', 'x' => 480, 'y' => 200, 'text' => ['value' => '开始'], 'properties' => []],
                ['id' => 'apply', 'type' => 'snaker:task', 'x' => 480, 'y' => 350, 'text' => ['value' => '发起申请'],
                 'properties' => ['assignee' => 'applicant', 'taskType' => 0, 'performType' => 0]],
                $task('archive_clerk', self::FQ_TASK, 500),
                $task('manager#postCodes', self::FQ_FORM, 650),
                ['id' => 'end', 'type' => 'snaker:end', 'x' => 480, 'y' => 800, 'text' => ['value' => '结束'], 'properties' => []],
            ],
            'edges' => [
                ['id' => 'e0', 'sourceNodeId' => 'start', 'targetNodeId' => 'apply', 'properties' => []],
                ['id' => 'e1', 'sourceNodeId' => 'apply', 'targetNodeId' => 'archive_clerk', 'properties' => []],
                ['id' => 'e2', 'sourceNodeId' => 'archive_clerk', 'targetNodeId' => 'manager#postCodes', 'properties' => []],
                ['id' => 'e3', 'sourceNodeId' => 'manager#postCodes', 'targetNodeId' => 'end', 'properties' => []],
            ],
        ], JSON_UNESCAPED_UNICODE);
    }
}

/** 记录 SPI 调用顺序，确保岗位去重、异常隔离与成员合并都可观察。 */
final class FormPostProvider implements PostUserProviderInterface
{
    /** @var string[] */
    public array $calls = [];

    /**
     * @param array<string, string[]> $members
     * @param array<string, \Throwable> $failures
     */
    public function __construct(
        private array $members,
        private array $failures = []
    ) {}

    public function findByPost(string $postCode): array
    {
        $this->calls[] = $postCode;
        if (isset($this->failures[$postCode])) {
            throw $this->failures[$postCode];
        }
        return $this->members[$postCode] ?? [];
    }
}
