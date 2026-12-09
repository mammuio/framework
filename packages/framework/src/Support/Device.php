<?php

declare(strict_types=1);

namespace Mammu\Support;

use Closure;
use RuntimeException;

/** Request-scoped user-agent inspection; a fresh parser is created for every call. */
final class Device {
    /** @var Closure(string): array<string, mixed>|null */
    private readonly ?Closure $parser;

    /** @param callable(string): array<string, mixed>|null $parser */
    public function __construct(?callable $parser = null) {
        $this->parser = $parser === null ? null : Closure::fromCallable($parser);
    }

    /**
     * @param array<string, mixed>|null $server
     * @return array<string, mixed>
     */
    public function getInfo(?string $agentDescription = null, ?array $server = null): array {
        $framework = empty($agentDescription);
        $agentDescription = $framework ? (string) (($server ?? $_SERVER)['HTTP_USER_AGENT'] ?? '') : $agentDescription;
        if ($agentDescription === '') {
            return [];
        }
        if ($this->parser !== null) {
            return array_merge(($this->parser)($agentDescription), ['framework' => $framework]);
        }
        $agentClass = 'Jenssegers\\Agent\\Agent';
        if (!class_exists($agentClass)) {
            throw new RuntimeException('Install jenssegers/agent to inspect user agents.');
        }
        $agent = new $agentClass();
        $agent->setUserAgent($agentDescription);
        $platform = $agent->platform();
        $browser = $agent->browser();

        return [
            'operationalSystem' => ['name' => $platform, 'version' => $agent->version($platform)],
            'browser' => ['engine' => $browser, 'version' => $agent->version($browser)],
            'device' => ['name' => $agent->device(), 'phone' => $agent->isPhone(), 'desktop' => $agent->isDesktop()],
            'framework' => $framework,
        ];
    }
}
