<?php

declare(strict_types=1);

namespace Jeeflow\Tests\Core;

use Jeeflow\Core\Domain\FlowData;
use Jeeflow\Core\Domain\ProcessInstance;
use Jeeflow\Core\Execution;
use Jeeflow\Core\Handler\AssignmentHandlerRegistry;
use Jeeflow\Core\Handler\Builtin\ApplicantDeptLeaderAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\ApplicantDeptMainLeaderAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\DeptMainLeaderAssignmentHandler;
use Jeeflow\Core\Handler\Builtin\TaskRoleAssigneeHandler;
use Jeeflow\Core\Model\TaskModel;
use Jeeflow\Core\ServiceContext;
use Jeeflow\Core\Spi\OrgUserProviderInterface;
use Jeeflow\Core\Spi\UserProviderInterface;
use PHPUnit\Framework\TestCase;

/**
 * P0-2：元数据早已宣称支持、实现却缺在引擎侧的三枚参与人处理类。
 *
 * 缺口的运行时后果：AssignmentHandlerRegistry::resolve() 回 null，
 * CreateTaskHandler 的 `if ($handler !== null)` 无 else、不打日志 ⇒
 * 任务生成但无任何办理人（OA「收文承办」永久卡死在「单位领导批示」即此）。
 *
 * 行为基准＝jeeflow-java OrgUserAssignmentHandlers 的同名内部类。
 */
final class OrgUserMainLeaderHandlerTest extends TestCase
{
    private const FQ_APPLICANT_MAIN = 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$ApplicantDeptMainLeaderAssignmentHandler';
    private const FQ_DEPT_MAIN = 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$DeptMainLeaderAssignmentHandler';
    private const FQ_TASK_ROLE = 'com.mldong.jeeflow.interceptor.impl.OrgUserAssignmentHandlers$TaskRoleAssigneeHandler';

    private MainLeaderOrgUserProvider $org;

    protected function setUp(): void
    {
        ServiceContext::clear();
        $this->org = new MainLeaderOrgUserProvider();
        ServiceContext::put(OrgUserProviderInterface::class, $this->org);
        ServiceContext::put(UserProviderInterface::class, new DeptUserProvider());
    }

    protected function tearDown(): void
    {
        ServiceContext::clear();
    }

    // ═══ 发起人所属部门分管领导 ═══════════════════════════════════════════════

    public function testApplicantMainLeaderTakesApplicantDeptNotOperatorDept(): void
    {
        // 发起人 u1（deptA）、操作人 u9（deptB）：必须取发起人的部门
        $got = (new ApplicantDeptMainLeaderAssignmentHandler())->assign(
            $this->execution(operator: 'u9', applicant: 'u1')
        );
        $this->assertSame('mainA', $got);
        $this->assertSame(['deptA'], $this->org->mainLeaderCalls);
        $this->assertSame([], $this->org->leaderCalls, '分管领导不得误查部门经理');
    }

    public function testApplicantMainLeaderIsEmptyWithoutProcessInstance(): void
    {
        $execution = new Execution();
        $execution->setArgs(FlowData::create());
        $execution->setOperator('u9');
        $this->assertNull((new ApplicantDeptMainLeaderAssignmentHandler())->assign($execution));
        $this->assertSame([], $this->org->mainLeaderCalls);
    }

    public function testApplicantMainLeaderIsEmptyWhenApplicantHasNoDept(): void
    {
        $got = (new ApplicantDeptMainLeaderAssignmentHandler())->assign(
            $this->execution(operator: 'u9', applicant: 'nodept')
        );
        $this->assertNull($got);
        $this->assertSame([], $this->org->mainLeaderCalls);
    }

    // ═══ 当前用户（任务操作人）所属部门分管领导 ═══════════════════════════════

    public function testDeptMainLeaderTakesOperatorDeptNotApplicantDept(): void
    {
        // 与上一枚互为对照：这里取操作人的部门
        $got = (new DeptMainLeaderAssignmentHandler())->assign(
            $this->execution(operator: 'u9', applicant: 'u1')
        );
        $this->assertSame('mainB', $got);
        $this->assertSame(['deptB'], $this->org->mainLeaderCalls);
    }

    public function testDeptMainLeaderIsEmptyWithoutOperator(): void
    {
        $execution = new Execution();
        $execution->setArgs(FlowData::create());
        $this->assertNull((new DeptMainLeaderAssignmentHandler())->assign($execution));
        $this->assertSame([], $this->org->mainLeaderCalls);
    }

    // ═══ 与经理版严格区分（同一夹具下两枚必须给出不同的人）════════════════════

    public function testMainLeaderHandlersDoNotConfuseWithManagerVersions(): void
    {
        // 经理版在引擎里只有 Applicant 那枚（DeptLeaderAssignmentHandler 是集成壳自建的），
        // 所以这里拿它当"分管领导不得走经理查询"的对照。
        $execution = $this->execution(operator: 'u9', applicant: 'u1');

        $this->assertSame('mainA', (new ApplicantDeptMainLeaderAssignmentHandler())->assign($execution));
        $this->assertSame('leaderA', (new ApplicantDeptLeaderAssignmentHandler())->assign(
            $this->execution(operator: 'u9', applicant: 'u1')
        ));
        $this->assertSame(['deptA'], $this->org->mainLeaderCalls);
        $this->assertSame(['deptA'], $this->org->leaderCalls);
    }

    // ═══ 任务节点唯一编码关联角色 ═════════════════════════════════════════════

    public function testTaskRoleUsesNodeNameAsRoleCodeAndPreservesOrder(): void
    {
        $got = (new TaskRoleAssigneeHandler())->assign($this->execution(nodeName: 'roleC'));
        $this->assertSame('roleC2,roleC1', $got);
        $this->assertSame(['roleC'], $this->org->roleCalls);
    }

    public function testTaskRoleIsEmptyWithoutNodeOrEmptyName(): void
    {
        $this->assertNull((new TaskRoleAssigneeHandler())->assign($this->execution()));
        $this->assertNull((new TaskRoleAssigneeHandler())->assign($this->execution(nodeName: '')));
        $this->assertSame([], $this->org->roleCalls, '无节点名不得白查一次');
    }

    public function testTaskRoleIsEmptyForUnknownRoleAndProviderThrowable(): void
    {
        $this->assertNull((new TaskRoleAssigneeHandler())->assign($this->execution(nodeName: 'ghost')));
        $this->assertNull((new TaskRoleAssigneeHandler())->assign($this->execution(nodeName: 'boom')));
    }

    public function testTaskRoleIsEmptyWithoutOrgProvider(): void
    {
        ServiceContext::remove(OrgUserProviderInterface::class);
        $this->assertNull((new TaskRoleAssigneeHandler())->assign($this->execution(nodeName: 'roleC')));
    }

    // ═══ 注册面：元数据宣称的三枚现在真的解析得到 ════════════════════════════

    public function testAllThreeResolveFromRegistryByJavaFqcn(): void
    {
        $registry = new AssignmentHandlerRegistry();

        $this->assertSame(self::FQ_APPLICANT_MAIN, ApplicantDeptMainLeaderAssignmentHandler::REGISTRATION_NAME);
        $this->assertSame(self::FQ_DEPT_MAIN, DeptMainLeaderAssignmentHandler::REGISTRATION_NAME);
        $this->assertSame(self::FQ_TASK_ROLE, TaskRoleAssigneeHandler::REGISTRATION_NAME);

        $this->assertInstanceOf(ApplicantDeptMainLeaderAssignmentHandler::class, $registry->resolve(self::FQ_APPLICANT_MAIN));
        $this->assertInstanceOf(DeptMainLeaderAssignmentHandler::class, $registry->resolve(self::FQ_DEPT_MAIN));
        $this->assertInstanceOf(TaskRoleAssigneeHandler::class, $registry->resolve(self::FQ_TASK_ROLE));
    }

    /**
     * 本轮的根因判据：P0-2 那三枚必须开箱可解析。
     *
     * 判据只钉本轮补的三枚，不铺成全量不变量——全量核对会当场红出两枚**既有**缺口
     * （`OrgUserAssignmentHandlers$ApplicantDeptLeaderAssignmentHandler` 引擎里有类但没
     * `REGISTRATION_NAME`、也没进注册表；`$DeptLeaderAssignmentHandler` 引擎根本没有类，
     * 由集成壳自建），那属另一轮的活，不在 P0-2 范围里混做。
     */
    public function testTheThreeP0TwoHandlersResolveFromRegistry(): void
    {
        $registry = new AssignmentHandlerRegistry();
        foreach ([
            self::FQ_APPLICANT_MAIN => ApplicantDeptMainLeaderAssignmentHandler::class,
            self::FQ_DEPT_MAIN => DeptMainLeaderAssignmentHandler::class,
            self::FQ_TASK_ROLE => TaskRoleAssigneeHandler::class,
        ] as $fqcn => $expected) {
            $this->assertSame($fqcn, $expected::REGISTRATION_NAME);
            $this->assertInstanceOf($expected, $registry->resolve($fqcn),
                $fqcn . ' 解析不到 ⇒ 运行时静默跳过、任务无办理人');
        }
    }

    private function execution(
        string $operator = 'u9',
        ?string $applicant = 'u1',
        ?string $nodeName = null
    ): Execution {
        $execution = new Execution();
        $execution->setArgs(FlowData::create());
        if ($operator !== '') {
            $execution->setOperator($operator);
        }
        if ($applicant !== null) {
            $instance = new ProcessInstance();
            $instance->setOperator($applicant);
            $execution->setProcessInstance($instance);
        }
        if ($nodeName !== null) {
            $model = new TaskModel();
            $model->setName($nodeName);
            $execution->setNodeModel($model);
        }
        return $execution;
    }
}

/** 部门 → 分管领导；同时记录三类查询各自的调用序。 */
final class MainLeaderOrgUserProvider implements OrgUserProviderInterface
{
    /** @var string[] */
    public array $leaderCalls = [];
    /** @var string[] */
    public array $mainLeaderCalls = [];
    /** @var string[] */
    public array $roleCalls = [];

    public function findByRole(string $roleCode): array
    {
        $this->roleCalls[] = $roleCode;
        return match ($roleCode) {
            'roleC' => ['roleC2', 'roleC1'],
            'boom' => throw new \RuntimeException('role lookup failed'),
            default => [],
        };
    }

    public function findDeptLeaders(string $deptId): array
    {
        $this->leaderCalls[] = $deptId;
        return match ($deptId) {
            'deptA' => ['leaderA'],
            'deptB' => ['leaderB'],
            default => [],
        };
    }

    public function findDeptMainLeaders(string $deptId): array
    {
        $this->mainLeaderCalls[] = $deptId;
        return match ($deptId) {
            'deptA' => ['mainA'],
            'deptB' => ['mainB'],
            default => [],
        };
    }
}

/** userId → deptId；u1 属 deptA、u9 属 deptB、nodept 无部门。 */
final class DeptUserProvider implements UserProviderInterface
{
    public function getUser(string $userId): ?array
    {
        return match ($userId) {
            'u1' => ['id' => 'u1', 'deptId' => 'deptA'],
            'u9' => ['id' => 'u9', 'deptId' => 'deptB'],
            default => ['id' => $userId, 'deptId' => null],
        };
    }
}