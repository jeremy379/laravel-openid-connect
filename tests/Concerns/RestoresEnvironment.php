<?php

namespace OpenIDConnect\Tests\Concerns;

trait RestoresEnvironment
{
    private array $originalEnvironment = [];

    protected function rememberEnvironment(array $keys): void
    {
        foreach ($keys as $key) {
            $this->originalEnvironment[$key] = [
                'process' => getenv($key),
                'env' => array_intersect_key($_ENV, [$key => true]),
                'server' => array_intersect_key($_SERVER, [$key => true]),
            ];
        }
    }

    protected function restoreEnvironment(): void
    {
        foreach ($this->originalEnvironment as $key => $original) {
            putenv($original['process'] === false ? $key : $key . '=' . $original['process']);
            unset($_ENV[$key], $_SERVER[$key]);
            $_ENV = array_replace($_ENV, $original['env']);
            $_SERVER = array_replace($_SERVER, $original['server']);
        }
    }
}
