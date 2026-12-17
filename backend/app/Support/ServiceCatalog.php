<?php
namespace App\Support;

use Illuminate\Support\Facades\{DB, Schema};

/**
 * Per-request memo of service_catalog payloads.
 *
 * Staff list endpoints check the service of every record; without this each record ran its own
 * table-existence and catalog queries. The instance is container-scoped, so it starts empty for every
 * request and queue job, and it is flushed whenever a service is created, updated or deleted.
 */
class ServiceCatalog
{
    private ?bool $exists = null;
    private array $payloads = [];

    public static function instance(): self
    {
        return app(self::class);
    }

    public static function flush(): void
    {
        app()->forgetInstance(self::class);
    }

    public function exists(): bool
    {
        return $this->exists ??= Schema::hasTable('service_catalog');
    }

    /** The decoded payload for a service key, or null when the catalog or the service does not exist. */
    public function payload(?string $key): ?array
    {
        $key = (string) $key;
        if (!array_key_exists($key, $this->payloads)) {
            $raw = $this->exists() ? DB::table('service_catalog')->where('key', $key)->value('payload') : null;
            $this->payloads[$key] = $raw === null ? null : (json_decode($raw, true) ?? []);
        }
        return $this->payloads[$key];
    }
}
