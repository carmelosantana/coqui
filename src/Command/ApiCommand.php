<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'api', description: 'Serve local HTTP chat on loopback. Requires COQUI_API_KEY.')]
final class ApiCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('port', null, InputOption::VALUE_REQUIRED, 'Loopback port', '3300')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Path to openclaw.json')
            ->addOption('workspace', null, InputOption::VALUE_REQUIRED, 'Shared session workspace');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) getenv('COQUI_API_KEY')) === '') {
            throw new \InvalidArgumentException('Set COQUI_API_KEY before starting the local API');
        }
        $port = filter_var($input->getOption('port'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (!$port) {
            throw new \InvalidArgumentException('Invalid port');
        }
        $path = $input->getOption('config') ?? (is_file('openclaw.json') ? 'openclaw.json' : null);
        if ($path !== null && !is_file($path)) {
            throw new \InvalidArgumentException('Config file missing');
        }
        putenv('COQUI_SERVER_CONFIG=' . ($path !== null ? realpath($path) : ''));
        putenv('COQUI_SERVER_WORKDIR=' . getcwd());
        if ($input->getOption('workspace') !== null) {
            putenv('COQUI_WORKSPACE=' . $input->getOption('workspace'));
        }
        $args = ['-d', 'display_errors=0', '-S', "127.0.0.1:$port", dirname(__DIR__, 2) . '/bin/http.php'];
        if (function_exists('pcntl_exec')) {
            pcntl_exec(PHP_BINARY, $args);
            throw new \RuntimeException('Cannot start HTTP server');
        }
        $server = proc_open([PHP_BINARY, ...$args], [STDIN, STDOUT, STDERR], $pipes);
        return $server ? proc_close($server) : Command::FAILURE;
    }
}
