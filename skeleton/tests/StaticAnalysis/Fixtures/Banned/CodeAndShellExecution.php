<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Banned;

/**
 * Fixture: code evaluation and shell execution, including the eval language
 * construct and the backtick operator. The backtick operator is identical to
 * shell_exec(), so it is reported under the shell_exec() ban. Never executed.
 */
final class CodeAndShellExecution
{
    public function codeEvaluation(string $code): void
    {
        eval($code); // EXPECT: ots.exec.eval
    }

    public function shellExecution(string $command): void
    {
        exec($command); // EXPECT: ots.exec.exec
        shell_exec($command); // EXPECT: ots.exec.shellExec
        system($command); // EXPECT: ots.exec.system
        passthru($command); // EXPECT: ots.exec.passthru
        popen($command, 'r'); // EXPECT: ots.exec.popen
    }

    public function backtickOperator(): void
    {
        `ls`; // EXPECT: ots.exec.shellExec
    }

    public function processFunctions(string $command): void
    {
        $pipes = [];
        proc_open($command, [], $pipes); // EXPECT: ots.exec.procOpen
        pcntl_exec($command); // EXPECT: ots.exec.pcntlExec
    }
}
