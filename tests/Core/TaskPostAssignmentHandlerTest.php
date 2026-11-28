<?php

declare(strict_types=1);

namespace Jeeflow\Tests\Core;

use Jeeflow\Core\Domain\FlowData;
use Jeeflow\Core\Execution;
use Jeeflow\Core\Handler\AssignmentHandlerRegistry;
use Jeeflow\Core\Handler\Builtin\TaskPostAssigneeHandler;
use Jeeflow\Core\Model\TaskModel;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\PostUserProviderInterface;
use PHPUnit\Framework\TestCase;

/** issues/259 任务节点唯一编码关联岗位。 */
final class TaskPostAssignmentHandlerTest extends TestCase
{
    private TaskPostProvider $provider;

    protected function setUp(): void
    {
        ServiceContext::clear();
        $this->provider = new TaskPostProvider([
            'postA' => ['userA', 'shared'],
            'postC' => ['userC2', 'userC1'],
            '0' => ['zeroUser'],
            'emptyPost' => [],
        ]);
        ServiceContext::put(PostUserProviderInterface::class, $this->provider);
    }

    protected function tearDown(): void
    {
        ServiceContext::clear();
    }

    public function testNodeCodeIsPassedToProviderAndOrderIsPreserved(): void
    {
        $this->assertSame('userC2,userC1', $this->assign('postC'));
        $this->assertSame(['postC'], $this->provider->calls);
    }

    public function testZeroPostCodeIsLegal(): void
    {
        $this->assertSame('zeroUser', $this->assign('0'));
        $this->assertSame(['0'], $this->provider->calls);
    }

    public function testMissingUnknownAndMemberlessPostsAreEmpty(): void
    {
        $this->assertNull($this->assign('ghost'));
        $this->assertNull($this->assign('emptyPost'));
        $this->assertSame(['ghost', 'emptyPost'], $this->provider->calls);
    }

    public function testNoNodeOrEmptyNodeCodeIsEmptyWithoutQuery(): void
    {
        $this->assertNull($this->assign(null));
        $this->assertNull($this->assign(''));
        $this->assertSame([], $this->provider->calls);
    }

    public function testMissingProviderIsEmpty(): void
    {
        ServiceContext::remove(PostUserProviderInterface::class);
        $this->assertNull($this->assign('postA'));
    }

    public function testProviderThrowableIsSwallowed(): void
    {
        ServiceContext::put(PostUserProviderInterface::class, new TaskPostProvider([], ['postA' => new \RuntimeException('lookup failed')]));
        $this->assertNull($this->assign('postA'));
    }

    public function testRegistrationNameResolvesToConcreteHandler(): void
    {
        $registry = new AssignmentHandlerRegistry();
        $this->assertSame(
            'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$TaskPostAssigneeHandler',
            TaskPostAssigneeHandler::REGISTRATION_NAME
        );
        $this->assertInstanceOf(TaskPostAssigneeHandler::class, $registry->resolve(TaskPostAssigneeHandler::REGISTRATION_NAME));
    }

    private function assign(?string $nodeKey): ?string
    {
        $execution = new Execution();
        $execution->setArgs(FlowData::create());
        if ($nodeKey !== null) {
            $model = new TaskModel();
            $model->setName($nodeKey);
            $execution->setNodeModel($model);
        }
        return (new TaskPostAssigneeHandler())->assign($execution);
    }
}

/** 记录岗位查询顺序，并可逐岗位注入异常。 */
final class TaskPostProvider implements PostUserProviderInterface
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
