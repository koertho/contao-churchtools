<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Command;

use Koertho\ContaoChurchTools\Api\ApiException;
use Koertho\ContaoChurchTools\Setup\TokenSetup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'church-tools:setup-token', description: 'Explicitly retrieve and verify the configured account token.')]
final class SetupTokenCommand extends Command
{
    public const string DEFAULT_ENV_FILE = '.env.local';
    public const string DEFAULT_ENV_VAR = 'CT_TOKEN';

    public function __construct(
        private readonly TokenSetup $setup,
        private readonly string $projectDir = '',
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('token-file', null, InputOption::VALUE_REQUIRED, 'Absolute path to a NEW local secret file (never overwritten).')
            ->addOption('env-file', null, InputOption::VALUE_OPTIONAL, 'Write the token to a dotenv file (defaults to .env.local in the project directory).', false)
            ->addOption('env-var', null, InputOption::VALUE_REQUIRED, 'Environment variable name used with --env-file (defaults to CT_TOKEN).')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite an existing variable in --env-file.')
            ->addOption('print', null, InputOption::VALUE_NONE, 'Print the verified token to stdout instead of writing a file.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $tokenFile = $input->getOption('token-file');
        $envFileOption = $input->getOption('env-file');
        $envVarOption = $input->getOption('env-var');
        $print = (bool) $input->getOption('print');
        $force = (bool) $input->getOption('force');

        $useTokenFile = $tokenFile !== null;
        $useEnvFile = $envFileOption !== false;
        $selectedModes = (int) $useTokenFile + (int) $useEnvFile + (int) $print;

        if ($selectedModes !== 1) {
            $errorOutput->writeln('<error>Specify exactly one output mode: --token-file, --env-file, or --print.</error>');

            return self::INVALID;
        }

        if ($force && !$useEnvFile) {
            $errorOutput->writeln('<error>The --force option can only be used with --env-file.</error>');

            return self::INVALID;
        }

        if ($envVarOption !== null && !$useEnvFile) {
            $errorOutput->writeln('<error>The --env-var option can only be used with --env-file.</error>');

            return self::INVALID;
        }

        if ($print && $output->isQuiet()) {
            $errorOutput->writeln('<error>The --print option cannot be used with --quiet.</error>', OutputInterface::VERBOSITY_QUIET);

            return self::INVALID;
        }

        if ($useTokenFile) {
            if (!is_string($tokenFile) || $tokenFile === '') {
                $errorOutput->writeln('<error>An explicit --token-file path is required.</error>');

                return self::INVALID;
            }
            try {
                $this->setup->save($tokenFile);
            } catch (ApiException $exception) {
                $errorOutput->writeln('<error>'.$exception->getMessage().'</error>');

                return self::FAILURE;
            }
            $output->writeln('Verified token saved with mode 0600. Configure its file reference explicitly.');

            return self::SUCCESS;
        }

        if ($useEnvFile) {
            if ($envFileOption === null) {
                $envFile = self::DEFAULT_ENV_FILE;
            } elseif (is_string($envFileOption) && $envFileOption !== '') {
                $envFile = $envFileOption;
            } else {
                $errorOutput->writeln('<error>An explicit --env-file path cannot be empty.</error>');

                return self::INVALID;
            }
            if (!str_starts_with($envFile, '/')) {
                if ($this->projectDir === '') {
                    $errorOutput->writeln('<error>A relative --env-file path requires a configured project directory.</error>');

                    return self::INVALID;
                }
                $envFile = rtrim($this->projectDir, '/').'/'.$envFile;
            }
            $envVar = $envVarOption ?? self::DEFAULT_ENV_VAR;
            if (!is_string($envVar) || !preg_match(TokenSetup::ENV_VAR_PATTERN, $envVar)) {
                $errorOutput->writeln('<error>Select a valid uppercase environment variable name (A-Z, 0-9, _).</error>');

                return self::INVALID;
            }
            try {
                $this->setup->saveToEnvFile($envFile, $envVar, $force);
            } catch (ApiException $exception) {
                $errorOutput->writeln('<error>'.$exception->getMessage().'</error>');

                return self::FAILURE;
            }
            $output->writeln(sprintf('Verified token saved as %s in %s.', $envVar, $envFile));

            return self::SUCCESS;
        }

        try {
            $token = $this->setup->retrieve();
        } catch (ApiException $exception) {
            $errorOutput->writeln('<error>'.$exception->getMessage().'</error>');

            return self::FAILURE;
        }
        $output->writeln($token, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
