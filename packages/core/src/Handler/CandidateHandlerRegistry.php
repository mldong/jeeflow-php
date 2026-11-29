<?php

declare(strict_types=1);

namespace Jeeflow\Core\Handler;

use Jeeflow\Core\Handler\Builtin\DeptLeaderCandidateHandler;
use Jeeflow\Core\Handler\Builtin\DeptMainLeaderCandidateHandler;
use Jeeflow\Core\Handler\Builtin\FormFieldCandidateHandler;
use Jeeflow\Core\Handler\Builtin\GlobalCandidateHandler;
use Jeeflow\Core\Handler\Builtin\PostCandidateHandler;
use Jeeflow\Core\Handler\Builtin\SameAsAssigneeCandidateHandler;
use Jeeflow\Core\Spi\CandidateHandlerInterface;

/**
 * 候选人处理器运行时注册表（对齐 Java Class.forName + CandidateHandler 模式）。
 *
 * 注册名统一使用 Java FQCN；BUILTINS 同时供 HandlerRegistry 生成元数据，
 * 避免“设计器有项、运行时取不到”的两份清单漂移。
 */
class CandidateHandlerRegistry
{
    public const TYPE = 'CandidateHandler';

    /** @var array<string, array{class-string<CandidateHandlerInterface>, string, int}> */
    public const BUILTINS = [
        GlobalCandidateHandler::REGISTRATION_NAME => [GlobalCandidateHandler::class, '指定用户和角色候选人', -9999],
        PostCandidateHandler::REGISTRATION_NAME => [PostCandidateHandler::class, '指定岗位候选人', 120],
        DeptLeaderCandidateHandler::REGISTRATION_NAME => [DeptLeaderCandidateHandler::class, '指定部门负责人候选人', 130],
        DeptMainLeaderCandidateHandler::REGISTRATION_NAME => [DeptMainLeaderCandidateHandler::class, '指定部门分管领导候选人', 140],
        SameAsAssigneeCandidateHandler::REGISTRATION_NAME => [SameAsAssigneeCandidateHandler::class, '与下一节点办理人一致候选人', 150],
        FormFieldCandidateHandler::REGISTRATION_NAME => [FormFieldCandidateHandler::class, '表单字段候选人', 160],
    ];

    /** @var array<string, CandidateHandlerInterface> */
    private array $handlers = [];
    /** @var CandidateHandlerInterface[] 全局候选源（先于节点 handler 与默认用户／角色并集） */
    private array $globalHandlers = [];

    public function __construct()
    {
        foreach (self::BUILTINS as $name => [$class]) {
            $this->register($name, new $class());
        }
    }

    public function register(string $name, CandidateHandlerInterface $handler): void
    {
        $this->handlers[$name] = $handler;
    }

    public function resolve(string $name): ?CandidateHandlerInterface
    {
        return $this->handlers[$name] ?? null;
    }

    /** @return string[] */
    public function listHandlers(): array
    {
        return array_keys($this->handlers);
    }

    public function registerGlobal(CandidateHandlerInterface $handler): void
    {
        $this->globalHandlers[] = $handler;
    }

    /** @return CandidateHandlerInterface[] */
    public function globalHandlers(): array
    {
        return $this->globalHandlers;
    }
}
