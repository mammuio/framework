<?php

declare(strict_types=1);

namespace Mammu\Queue\Command;

use InvalidArgumentException;
use LogicException;
use Mammu\Queue\OutboxControl;
use Mammu\Queue\OutboxControlInstaller;
use Mammu\Queue\OutboxManifest;
use Mammu\Queue\OutboxReceiptStore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

/** Explicit administration; no implicit schema changes or job execution. */
final class OutboxControlCommand extends Command {
    public function __construct(private readonly CommandContext $context) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('queue:outbox:control')->setDescription('Administer catalog, quarantine, certificates and fenced compaction')
            ->addArgument('action', InputArgument::REQUIRED, 'install|destination|generation|bind-source|freeze|inventory|quarantine|certify|certificate|verify-copy|compact|reconcile');
        foreach (['database', 'destination', 'source-id', 'identity', 'inventory', 'operation', 'output', 'copy', 'actor', 'reason'] as $name) {
            $this->addOption($name, null, InputOption::VALUE_REQUIRED, $name);
        }
        $this->addOption('source', null, InputOption::VALUE_REQUIRED, 'Origin database key', 'default')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Capture or batch limit', '100');
    }

    private function target(): OutboxReceiptStore {
        $store = $this->context->store();
        if (!$store instanceof OutboxReceiptStore) {
            throw new LogicException('Target does not support controlled receipts.');
        }
        return $store;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $action = $input->getArgument('action');
        if (!in_array($action, ['install','destination','generation','bind-source','freeze','inventory','quarantine','certify','certificate','verify-copy','compact','reconcile'], true)) {
            throw new InvalidArgumentException('Unknown control action.');
        }
        $limit = CommandOptions::number($input, 'limit', 1, $action === 'compact' ? 1000 : 100000);
        $sourceKey = CommandOptions::required($input, 'source');
        $outputPath = $input->getOption('output') === null ? null : CommandOptions::required($input, 'output');
        if ($outputPath !== null) {
            CommandOptions::output($outputPath);
        }
        if ($action === 'install') {
            $database = CommandOptions::required($input, 'database');
            (new OutboxControlInstaller($database, $this->context->databases()))->install();
            $output->writeln('Authority installed; keep backup/recovery separate from origin/queue.');
            return Command::SUCCESS;
        }
        $actor = CommandOptions::required($input, 'actor');
        $reason = CommandOptions::required($input, 'reason');
        if (strlen($actor) > 128 || strlen($reason) > 1024) {
            throw new InvalidArgumentException('Actor or reason exceeds its limit.');
        }
        $required = match ($action) {
            'destination' => ['destination'],
            'generation' => ['source-id'],
            'bind-source', 'quarantine' => ['identity'],
            'inventory' => ['identity', 'inventory'],
            'certify', 'certificate', 'compact', 'reconcile' => ['operation'],
            'verify-copy' => ['operation', 'copy'],
            default => [],
        };
        foreach ($required as $option) {
            CommandOptions::required($input, $option);
        }
        if (in_array('operation', $required, true)
            && preg_match('/\A[a-f0-9]{32}\z/', CommandOptions::required($input, 'operation')) !== 1) {
            throw new InvalidArgumentException('Operation must contain 32 hexadecimal characters.');
        }
        foreach (['destination', 'source-id'] as $name) {
            if (in_array($name, $required, true)) {
                OutboxControl::identityName(CommandOptions::required($input, $name));
            }
        }
        $documents = [];
        foreach (['identity', 'inventory', 'copy'] as $name) {
            if (in_array($name, $required, true)) {
                $documents[$name] = CommandOptions::document($input, $name);
            }
        }
        $control = OutboxControl::configured($this->context->config(), $this->context->databases());
        $source = fn () => $this->context->source($sourceKey);
        $operation = fn () => CommandOptions::required($input, 'operation');
        $identity = fn () => $documents['identity'];
        $result = ['action' => $action, 'success' => true];
        switch ($action) {
            case 'destination':
                $target = $this->target();
                $result = $control->registerDestination(CommandOptions::required($input, 'destination'), $target, $actor, $reason);
                $target->bindOutbox($result);
                break;
            case 'generation':
                $binding = $this->target()->outboxBinding();
                if ($binding === null) {
                    throw new LogicException('Target is not bound yet.');
                }
                $result = $control->registerGeneration($binding, CommandOptions::required($input, 'source-id'), $actor, $reason);
                break;
            case 'bind-source': $control->bindSource($source(), $identity(), $actor, $reason);
                break;
            case 'freeze': $result = $control->freeze($source(), $actor, $reason);
                break;
            case 'inventory': $control->inventory($identity(), $documents['inventory'], $actor, $reason);
                break;
            case 'quarantine': $control->quarantine($identity(), $actor, $reason);
                break;
            case 'certify': $result = $control->certify($source(), $this->target(), $operation(), $actor, $reason, $limit);
                break;
            case 'certificate':
                $result = $control->certificate($operation());
                if ($result === null) {
                    throw new LogicException('Certificate does not exist.');
                }
                break;
            case 'verify-copy': $control->confirmCertificateCopy($operation(), CommandOptions::required($input, 'copy'), $actor, $reason);
                break;
            case 'compact': $result = $control->compact($this->target(), $operation(), $limit, $actor, $reason);
                break;
            case 'reconcile': $control->reconcile($this->target(), $operation(), $actor, $reason);
                break;
        }
        if ($outputPath !== null) {
            OutboxManifest::save($result, $outputPath);
        }
        $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }
}
