<?php

namespace Tests\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use RuntimeException;

/** A cache that answers everything with an error, as when Redis is gone. */
trait BrokenCache
{
    private function brokenStore(): Store
    {
        return new class implements LockProvider, Store
        {
            private function gone(): never
            {
                throw new RuntimeException('Connection refused');
            }

            public function get($key): mixed
            {
                $this->gone();
            }

            public function many(array $keys): array
            {
                $this->gone();
            }

            public function put($key, $value, $seconds): bool
            {
                $this->gone();
            }

            public function putMany(array $values, $seconds): bool
            {
                $this->gone();
            }

            public function increment($key, $value = 1): int
            {
                $this->gone();
            }

            public function decrement($key, $value = 1): int
            {
                $this->gone();
            }

            public function forever($key, $value): bool
            {
                $this->gone();
            }

            public function touch($key, $seconds): bool
            {
                $this->gone();
            }

            public function forget($key): bool
            {
                $this->gone();
            }

            public function flush(): bool
            {
                $this->gone();
            }

            public function getPrefix(): string
            {
                return '';
            }

            public function lock($name, $seconds = 0, $owner = null): never
            {
                $this->gone();
            }

            public function restoreLock($name, $owner): never
            {
                $this->gone();
            }
        };
    }
}
