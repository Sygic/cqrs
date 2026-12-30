<?php

declare(strict_types=1);

namespace CQRS\CommandHandling;

use CQRS\CommandHandling\TransactionManager\TransactionManagerInterface;
use CQRS\EventHandling\Publisher\EventPublisherInterface;
use Throwable;

/**
 * Process Commands and pass them to their handlers in sequential order.
 *
 * If commands are triggered within command handlers, this command bus puts
 * them on a stack and waits with the execution to allow sequential processing
 * and avoiding nested transactions.
 *
 * Any command handler execution can be wrapped by additional handlers to form
 * a chain of responsibility. To control this process you can pass an array of
 * proxy factories into the CommandBusInterface. The factories are iterated in REVERSE
 * order and get passed the current handler to stack the chain of
 * responsibility. That means the proxy factory registered FIRST is the one
 * that wraps itself around the previous handlers LAST.
 */
class SequentialCommandBus implements CommandBusInterface
{
    /**
     * @var array<object>
     */
    private array $commandStack = [];

    private bool $executing = false;

    public function __construct(
        private readonly CommandHandlerLocatorInterface $locator,
        private readonly TransactionManagerInterface $transactionManager,
        private readonly EventPublisherInterface $eventPublisher
    ) {
    }

    /**
     * Sequentially execute commands
     *
     * If any command throws, the transaction is rolled back, the commands still waiting on the stack are discarded
     * and the throwable is rethrown. The bus stays usable, it may be shared by many requests of a long-running process.
     *
     * @throws Throwable
     */
    #[\Override]
    public function dispatch(object $command): void
    {
        $this->commandStack[] = $command;

        if ($this->executing) {
            return;
        }

        $this->transactionManager->begin();

        try {
            while ($command = array_shift($this->commandStack)) {
                $this->invokeHandler($command);
            }

            $this->eventPublisher->publishEvents();
            $this->transactionManager->commit();
        } catch (Throwable $e) {
            $this->commandStack = [];
            $this->transactionManager->rollback();

            throw $e;
        }
    }

    /**
     * @throws Throwable
     */
    protected function invokeHandler(object $command): void
    {
        try {
            $this->executing = true;

            $commandType = $command::class;
            $handler = $this->locator->get($commandType);
            $handler($command);
        } finally {
            $this->executing = false;
        }
    }
}
