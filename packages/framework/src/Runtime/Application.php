<?php

declare(strict_types=1);

namespace Mammu\Runtime;

use Mammu\Foundation\ConfigRepository;
use Mammu\Foundation\Container;
use Mammu\Foundation\ErrorHandler;
use Mammu\Http\HttpResponseException;
use Mammu\Http\Response;
use Mammu\Http\Router;
use Mammu\Monitor\Config as MonitorConfig;
use Mammu\Monitor\Monitor;
use RuntimeException;
use Throwable;

/**
 * Managed application runtime coordinating request execution, buffers, container scope resets, and error handling.
 */
final class Application {
    private Execution $execution;
    private bool $warmedUp = false;
    private readonly Monitor $monitor;

    /** @var callable(self): void|null */
    private $warmer = null;

    public function __construct(
        private readonly ConfigRepository $config = new ConfigRepository(),
        private readonly Container $container = new Container(),
        private readonly ?ErrorHandler $errorHandler = null,
        ?Monitor $monitor = null,
    ) {
        $this->execution = new Execution();
        $this->container->instance(ConfigRepository::class, $this->config);
        $this->container->instance(Container::class, $this->container);

        $dbConfigs = $config->get('db', []);
        $environment = $config->get('environment');
        $this->monitor = $monitor ?? new Monitor(
            MonitorConfig::fromRepository($config),
            is_array($dbConfigs) ? $dbConfigs : [],
            environment: is_string($environment) && $environment !== '' ? $environment : null,
        );

        $this->execution->registerResettable($this->container);
        $this->execution->registerResettable($this->monitor);
    }

    public function config(): ConfigRepository {
        return $this->config;
    }

    public function container(): Container {
        return $this->container;
    }

    public function monitor(): Monitor {
        return $this->monitor;
    }

    public function registerResettable(ResettableInterface $service): void {
        $this->execution->registerResettable($service);
    }

    /**
     * @param callable(): void $hook
     */
    public function registerBeforeHook(callable $hook): void {
        $this->execution->registerBeforeHook($hook);
    }

    /**
     * @param callable(): void $hook
     */
    public function registerAfterHook(callable $hook): void {
        $this->execution->registerAfterHook($hook);
    }

    /**
     * @param callable(self): void|null $warmer
     */
    public function warmup(?callable $warmer = null): void {
        if ($warmer !== null) {
            $this->warmer = $warmer;
        }

        if ($this->warmedUp) {
            return;
        }

        if ($this->warmer !== null) {
            ($this->warmer)($this);
        }

        $this->warmedUp = true;
    }

    /**
     * Executes a single request lifecycle.
     *
     * @param callable(self): mixed $handler
     * @param callable(array{body: string, status: int, headers: array<string, string>}): void|null $emitter
     */
    public function run(callable $handler, ?callable $emitter = null): void {
        $bufferLevel = ob_get_level();
        $errorHandler = $this->errorHandler ?? new ErrorHandler(
            debug: (bool) $this->config->get('settings.debug', false),
        );

        $this->execution->run(function () use ($handler, $emitter, $bufferLevel, $errorHandler): void {
            RequestScope::begin();
            Router::$auth = [];
            error_clear_last();
            $this->monitor->resetRequest();

            if (!headers_sent()) {
                http_response_code(200);
            }

            $this->monitor->boot();

            ob_start();
            $status = 200;
            $headers = [];
            $body = '';

            try {
                $result = $handler($this);

                if ($result instanceof Response) {
                    $body = $result->body;
                    $status = $result->status;
                    $headers = $result->headers;
                } elseif (is_array($result) && isset($result['body'], $result['status'])) {
                    $body = is_string($result['body']) ? $result['body'] : '';
                    $status = is_int($result['status']) ? $result['status'] : 200;
                    $headers = is_array($result['headers'] ?? null) ? $result['headers'] : [];
                } elseif (is_string($result)) {
                    $body = $result;
                }
            } catch (HttpResponseException $e) {
                $response = $e->getResponse();
                $body = $response->body;
                $status = $response->status;
                $headers = $response->headers;
            } catch (Throwable $e) {
                $this->monitor->exception($e);
                $handled = $errorHandler->handle($e);
                $status = $handled['status'];
                $headers = ['Content-Type' => 'application/json'];
                $encoded = json_encode($handled['payload'], JSON_INVALID_UTF8_SUBSTITUTE);
                $body = $encoded !== false ? $encoded : '{"message":"Internal server error"}';
                $this->closeBuffers($bufferLevel, false);
            }

            $this->closeBuffers($bufferLevel + 1, true);
            $output = ob_get_level() > $bufferLevel ? (string) ob_get_clean() : '';
            $fullBody = $output . $body;

            if ($emitter !== null) {
                $emitter([
                    'body' => $fullBody,
                    'status' => $status,
                    'headers' => $headers,
                ]);
            } else {
                if (!headers_sent()) {
                    http_response_code($status);
                    foreach ($headers as $name => $value) {
                        header(str_replace(["\r", "\n"], '', (string) $name) . ': '
                            . str_replace(["\r", "\n"], '', (string) $value));
                    }
                }
                echo $fullBody;
            }

            $this->monitor->flush($status);
        }, function () use ($bufferLevel): void {
            Router::$auth = [];
            $this->monitor->resetRequest();
            try {
                $this->closeBuffers($bufferLevel, false);
            } finally {
                RequestScope::end();
            }
        });
    }

    /**
     * Non-removable output buffers invalidate the worker instead of causing an infinite loop.
     */
    private function closeBuffers(int $target, bool $flush): void {
        while (ob_get_level() > $target) {
            $status = ob_get_status();
            if (($status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                throw new RuntimeException('Output buffer cannot be removed');
            }

            if ($flush) {
                ob_end_flush();
            } else {
                ob_end_clean();
            }
        }
    }
}
