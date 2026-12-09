<?php

use App\Ssh\DatabaseCopier;
use App\Ssh\RemoteMysql;
use App\Ssh\SshConnection;
use App\Ssh\SshException;
use App\Support\KeepAlive;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Symfony\Component\Process\Process as SymfonyProcess;

function sshTo(string $host = '203.0.113.10', string $user = 'forge'): SshConnection
{
    return new SshConnection($host, 22, $user, '/keys/id_ed25519', storage_path('framework/testing/known_hosts'), 15, 120);
}

function commandLine(PendingProcess $process): string
{
    return implode(' ', (array) $process->command);
}

afterEach(fn () => KeepAlive::using(null));

it('sends the script on stdin and never on the command line', function () {
    Process::fake(fn () => Process::result("done\n"));

    $result = sshTo()->run("mysql --password='hunter2' -e 'select 1'");

    expect($result->trimmed())->toBe('done');

    Process::assertRan(function (PendingProcess $process) {
        $command = commandLine($process);

        return str_contains((string) $process->input, 'hunter2')
            && ! str_contains($command, 'hunter2')
            && str_starts_with($command, 'ssh -i /keys/id_ed25519 -p 22 ')
            && str_ends_with($command, 'forge@203.0.113.10 bash -s')
            && str_contains($command, 'BatchMode=yes')
            && str_contains($command, 'IdentitiesOnly=yes')
            && str_contains($command, 'ConnectTimeout=15')
            && $process->timeout === 120;
    });
});

it('wraps the script so one command cannot swallow the lines after it', function () {
    Process::fake(fn () => Process::result(''));

    sshTo()->run("cat\necho after", 30);

    Process::assertRan(fn (PendingProcess $process) => str_starts_with((string) $process->input, "set -euo pipefail\n__fm_main() {\ncat\necho after\n}\n")
        && str_contains((string) $process->input, '__fm_main </dev/null')
        && $process->timeout === 30);
});

it('throws with what the server said when a script fails', function () {
    Process::fake(fn () => Process::result(output: '', errorOutput: "mysqldump: Got error: 1045\n", exitCode: 2));

    expect(fn () => sshTo()->run('false'))
        ->toThrow(SshException::class, 'Command on forge@203.0.113.10 failed (exit 2): mysqldump: Got error: 1045');
});

it('returns a failure instead of throwing when asked to', function () {
    Process::fake(fn () => Process::result(output: "partial\n", errorOutput: 'nope', exitCode: 1));

    $result = sshTo()->tryRun('false');

    expect($result->failed())->toBeTrue()
        ->and($result->exitCode)->toBe(1)
        ->and($result->trimmed())->toBe('partial');
});

it('reports a timeout as an SSH error that names the server', function () {
    Process::fake(function () {
        throw new ProcessTimedOutException(
            new SymfonyTimedOut(new SymfonyProcess(['true'], timeout: 30), SymfonyTimedOut::TYPE_GENERAL),
            Process::result(''),
        );
    });

    expect(fn () => sshTo()->run('sleep 600', 30))
        ->toThrow(SshException::class, 'Command on forge@203.0.113.10 timed out after 30s.');
});

it('knows whether a server answers', function (Closure $fake, bool $expected) {
    Process::fake($fake);

    expect(sshTo()->reachable())->toBe($expected);
})->with([
    'answers' => [fn () => Process::result("fm-ok\n"), true],
    'permission denied' => [fn () => Process::result(errorOutput: 'Permission denied (publickey).', exitCode: 255), false],
    'answers with something else' => [fn () => Process::result("Welcome\n"), false],
]);

it('shows signs of life while a command is still running, at most once every few seconds', function () {
    Process::fake(fn () => Process::describe()->output('working')->runsFor(iterations: 4)->exitCode(0));

    $beats = 0;
    KeepAlive::using(function () use (&$beats) {
        $beats++;
    });

    $result = sshTo()->run('sleep 600');

    expect($result->trimmed())->toBe('working')
        ->and($beats)->toBe(1);
});

it('quotes a remote command for use in a local pipeline', function () {
    $command = sshTo('203.0.113.20', 'shop')->shellCommand("bash -c 'echo \$HOME'");

    expect($command)
        ->toStartWith("'ssh' '-i' '/keys/id_ed25519'")
        ->toContain("'shop@203.0.113.20'")
        ->toEndWith("'bash -c '\\''echo \$HOME'\\'''");
});

describe('database copy', function () {
    /** @return array{RemoteMysql, RemoteMysql} */
    function openDatabases(): array
    {
        $source = new RemoteMysql(sshTo('203.0.113.10'), ['database' => 'shop', 'username' => 'forge', 'password' => 'old-secret-pw']);
        $target = new RemoteMysql(sshTo('203.0.113.20'), ['database' => 'shop', 'username' => 'shop', 'password' => 'new-secret-pw']);

        (new ReflectionProperty($source, 'configFile'))->setValue($source, '.fm-source.cnf');
        (new ReflectionProperty($target, 'configFile'))->setValue($target, '.fm-target.cnf');

        return [$source, $target];
    }

    it('pipes the dump on the old server straight into the import on the new one', function () {
        Process::fake(fn () => Process::result(''));
        [$source, $target] = openDatabases();

        (new DatabaseCopier)->copy($source, $target, 3600);

        // One pipeline on this host; anything else is a question asked of a server over SSH.
        Process::assertRanTimes(fn (PendingProcess $process) => $process->command[0] === 'bash', 1);
        Process::assertRan(function (PendingProcess $process) {
            if ($process->command[0] !== 'bash') {
                return false;
            }

            [$bash, $option, $pipefail, $c, $pipeline] = $process->command;
            [$dump, $import] = explode(' | ', $pipeline, 2) + [1 => ''];

            return [$bash, $option, $pipefail, $c] === ['bash', '-o', 'pipefail', '-c']
                && $process->timeout === 3600
                && str_contains($dump, "'forge@203.0.113.10'") && str_contains($dump, 'mysqldump')
                && str_contains($import, "'forge@203.0.113.20'") && str_contains($import, 'gunzip -c | mysql')
                && ! str_contains($pipeline, 'old-secret-pw')
                && ! str_contains($pipeline, 'new-secret-pw');
        });
    });

    it('fails with the reason when either side of the pipe fails', function () {
        Process::fake(fn () => Process::result(errorOutput: "ERROR 1049 (42000): Unknown database 'shop'\n", exitCode: 1));
        [$source, $target] = openDatabases();

        expect(fn () => (new DatabaseCopier)->copy($source, $target, 3600))
            ->toThrow(RuntimeException::class, "The database copy failed (exit 1): ERROR 1049 (42000): Unknown database 'shop'");
    });

    it('explains what to do when the new server will not let an ordinary user create triggers', function () {
        Process::fake(fn () => Process::result(
            errorOutput: 'ERROR 1419 (HY000) at line 222: You do not have the SUPER privilege and binary logging is enabled',
            exitCode: 1,
        ));
        [$source, $target] = openDatabases();

        expect(fn () => (new DatabaseCopier)->copy($source, $target, 3600))
            ->toThrow(RuntimeException::class, 'SET PERSIST log_bin_trust_function_creators = 1;');
    });

    it('fails when the copy runs out of time', function () {
        Process::fake(function (PendingProcess $process) {
            if ($process->command[0] !== 'bash') {
                return Process::result('');
            }

            throw new ProcessTimedOutException(
                new SymfonyTimedOut(new SymfonyProcess(['true'], timeout: 3600), SymfonyTimedOut::TYPE_GENERAL),
                Process::result(''),
            );
        });
        [$source, $target] = openDatabases();

        expect(fn () => (new DatabaseCopier)->copy($source, $target, 3600))
            ->toThrow(RuntimeException::class, 'The database copy did not finish within 3600s.');
    });

    it('writes MySQL credentials to an owner-only file over stdin and removes it afterwards', function () {
        $scripts = [];
        Process::fake(function (PendingProcess $process) use (&$scripts) {
            $scripts[] = ['command' => commandLine($process), 'input' => (string) $process->input];

            return Process::result('');
        });

        $mysql = new RemoteMysql(sshTo(), ['database' => 'shop', 'username' => 'forge', 'password' => 'p@ss "quoted" \\ word']);
        $command = $mysql->using(fn (RemoteMysql $open) => $open->importCommand());

        expect($scripts)->toHaveCount(2)
            ->and($scripts[0]['input'])->toContain('umask 077', '[client]', 'user=', 'host="127.0.0.1"', 'port=3306')
            ->and($scripts[0]['input'])->toContain('password="p@ss \\"quoted\\" \\\\ word"')
            ->and($scripts[0]['command'])->not->toContain('p@ss')
            ->and($scripts[1]['input'])->toContain('rm -f "$HOME/.fm-')
            ->and($command)->not->toContain('p@ss');
    });
});
