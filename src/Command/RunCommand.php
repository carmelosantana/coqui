<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Command;

use CoquiBot\Coqui\Agent\AgentRunner;
use CoquiBot\Coqui\Config\BootManager;
use CoquiBot\Coqui\Config\OpenClawConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'run', description: 'Chat in the terminal or send one prompt')]
final class RunCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('workdir', null, InputOption::VALUE_REQUIRED, 'Directory for config and relative workspace paths', getcwd() ?: '.')
            ->addOption('workspace', null, InputOption::VALUE_REQUIRED, 'Starting directory and session store')
            ->addOption('sandbox', null, InputOption::VALUE_NONE, 'Force read-only tools and sandboxed shell commands for this invocation')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Path to openclaw.json')
            ->addOption('model', 'm', InputOption::VALUE_REQUIRED, 'Provider/model (default codex/default)')
            ->addOption('session', 's', InputOption::VALUE_REQUIRED, 'Resume a local session by ID')
            ->addOption('new', null, InputOption::VALUE_NONE, 'Start fresh (default)')
            ->addOption('prompt', 'p', InputOption::VALUE_REQUIRED, 'Send one prompt and exit')
            ->addOption('no-terminal', null, InputOption::VALUE_NONE, 'Require a prompt')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'One-shot output (text or json)', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dir = realpath((string) $input->getOption('workdir'));
        if (!$dir || !is_dir($dir)) {
            throw new \InvalidArgumentException('Invalid working directory');
        }
        $path = $input->getOption('config') ?? $dir . '/openclaw.json';
        $config = $input->getOption('config') !== null || is_file($path)
            ? OpenClawConfig::fromFile($path) : OpenClawConfig::fromArray([]);
        if ($input->getOption('sandbox')) {
            $config = $config->withSandbox();
        }
        $model = $config->resolveModel($input->getOption('model') ?? ($config->getPrimaryModel() ?: 'codex/default'));
        $prompt = $input->getOption('prompt');
        if (($input->getOption('no-terminal') && $prompt === null) || ($prompt !== null && trim($prompt) === '')) {
            throw new \InvalidArgumentException('Provide a nonempty --prompt');
        }
        if (!in_array($input->getOption('format'), ['text', 'json'], true)) {
            throw new \InvalidArgumentException('Choose text or json');
        }

        $session = $input->getOption('session');
        if ($session !== null && $input->getOption('new')) {
            throw new \InvalidArgumentException('Cannot combine --new and --session');
        }
        $boot = $runner = $tools = null;
        $open = static fn () => new BootManager($config, $dir, $input->getOption('workspace') ?? (getenv('COQUI_WORKSPACE') ?: null));
        if ($session !== null) {
            $boot = $open();
            $saved = $boot->storage->session($session);
            if ($saved['parent_id'] !== null) {
                throw new \InvalidArgumentException('Cannot resume a child session. Use /jobs in its parent.');
            }
            if ($input->getOption('model') !== null && $model !== $saved['model']) {
                throw new \InvalidArgumentException('Start a new session to change models');
            }
            $model = $saved['model'];
        }
        if ($prompt === null) {
            $access = $config->get('tools.sandbox') === true ? 'read-only sandbox' : 'host access';
            $output->writeln("Coqui · $model · $access · /help", OutputInterface::OUTPUT_RAW);
        }
        while (true) {
            $text = $prompt;
            if ($text === null) {
                $output->write('You: ');
                $line = fgets(STDIN);
                if ($line === false || in_array(trim($line), ['/quit', '/exit'], true)) {
                    return Command::SUCCESS;
                }
                $text = trim($line);
                if ($text === '') {
                    continue;
                }
                if ($text === '/help') {
                    $output->writeln('/tools  /sessions  /jobs  /new  /quit');
                    continue;
                }
                if ($text === '/new') {
                    $session = $runner = null;
                    continue;
                }
            }
            try {
                $boot ??= $open();
                if ($prompt === null && $text === '/sessions') {
                    foreach ($boot->storage->sessions() as $row) {
                        $output->writeln(implode('  ', $row), OutputInterface::OUTPUT_RAW);
                    }
                    continue;
                }
                if ($prompt === null && $text === '/jobs') {
                    $jobs = $session === null ? [] : $boot->storage->children($session);
                    if (!$jobs) {
                        $output->writeln('No child agents');
                    }
                    foreach ($jobs as $job) {
                        $output->writeln($job['id'] . '  ' . $job['status'] . '  ' . ($job['answer'] ?? $job['error'] ?? $job['prompt']), OutputInterface::OUTPUT_RAW);
                    }
                    continue;
                }
                $tools ??= $boot->tools();
                $runner ??= new AgentRunner($config, $boot->workspace, $boot->storage, $tools);
                if ($prompt === null && $text === '/tools') {
                    foreach ($runner->tools($session) as $tool) {
                        $output->writeln($tool->name() . '  ' . $tool->description(), OutputInterface::OUTPUT_RAW);
                    }
                    continue;
                }
                $session ??= $boot->storage->createSession($model);
                $content = $runner->ask($session, $text);
                $output->writeln($prompt !== null && $input->getOption('format') === 'json'
                    ? json_encode(compact('session', 'model', 'content'), JSON_THROW_ON_ERROR)
                    : $content, OutputInterface::OUTPUT_RAW);
                if ($prompt !== null) {
                    return Command::SUCCESS;
                }
            } catch (\Throwable $e) {
                if ($prompt !== null) {
                    throw $e;
                }
                $output->writeln($e->getMessage(), OutputInterface::OUTPUT_RAW);
            }
        }
    }
}
