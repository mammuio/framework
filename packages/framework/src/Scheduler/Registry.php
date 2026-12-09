<?php

declare(strict_types=1);

namespace Mammu\Scheduler;

use InvalidArgumentException;
use LogicException;

final class Registry {
    /** @var array<string, Task> */
    private array $tasks = [];

    public function register(Task $task): void {
        if (isset($this->tasks[$task->id])) {
            throw new InvalidArgumentException('Task already registered: ' . $task->id);
        }
        $this->tasks[$task->id] = $task;
    }

    /**
     * @return list<Task>
     */
    public function all(): array {
        $visited = [];
        $visiting = [];
        $visit = function (string $id) use (&$visit, &$visited, &$visiting): void {
            if (isset($visiting[$id])) {
                throw new LogicException('Scheduler dependency cycle: ' . $id);
            }
            if (isset($visited[$id])) {
                return;
            }
            $task = $this->get($id);
            $visiting[$id] = true;
            foreach ($task->dependencies as $dependency) {
                $visit($dependency);
            }
            unset($visiting[$id]);
            $visited[$id] = true;
        };

        foreach (array_keys($this->tasks) as $id) {
            $visit($id);
        }

        return array_values($this->tasks);
    }

    public function get(string $id): Task {
        return $this->tasks[$id] ?? throw new InvalidArgumentException('Unknown task: ' . $id);
    }
}
