<?php

declare(strict_types=1);

namespace CrisperCode\Sentry;

use Sentry\Dsn;

/** Env contract for Sentry. An empty DSN is the off switch. */
final readonly class SentryConfig
{
    /**
     * Below 1.0 because a sampled request sends its transaction synchronously,
     * inside its own response time.
     */
    public const float DEFAULT_TRACES_SAMPLE_RATE = 0.2;

    public function __construct(
        public string $dsn = '',
        public float $tracesSampleRate = self::DEFAULT_TRACES_SAMPLE_RATE,
        public bool $enableLogs = true,
    ) {
        if ($this->tracesSampleRate < 0.0 || $this->tracesSampleRate > 1.0) {
            throw new \InvalidArgumentException(
                "tracesSampleRate must be between 0.0 and 1.0, got {$this->tracesSampleRate}"
            );
        }
    }

    /**
     * Reads SENTRY_DSN, SENTRY_TRACES_SAMPLE_RATE and SENTRY_ENABLE_LOGS.
     *
     * The rate is clamped rather than validated: a typo in a hand-edited .env
     * must not stop the app booting.
     */
    public static function fromEnvironment(): self
    {
        $dsn = getenv('SENTRY_DSN');
        $rate = getenv('SENTRY_TRACES_SAMPLE_RATE');
        $logs = getenv('SENTRY_ENABLE_LOGS');

        return new self(
            // A padded value would read as enabled and then fail to parse.
            dsn: is_string($dsn) ? trim($dsn) : '',
            tracesSampleRate: is_numeric($rate)
                ? max(0.0, min(1.0, (float) $rate))
                : self::DEFAULT_TRACES_SAMPLE_RATE,
            // Only an explicit falsehood turns logs off.
            enableLogs: !in_array(strtolower(trim((string) $logs)), ['0', 'false', 'off', 'no'], true),
        );
    }

    public function enabled(): bool
    {
        return trim($this->dsn) !== '';
    }

    /**
     * The options array for \Sentry\init().
     *
     * @return array<string, mixed>
     */
    public function toOptions(string $environment, ?string $release): array
    {
        $options = [
            'dsn' => $this->dsn,
            'traces_sample_rate' => $this->tracesSampleRate,
            'environment' => $environment,
            // The SDK's defaults collect IPs, cookies, headers, bodies and query
            // data. This is what it collected before data_collection replaced
            // send_default_pii: request bodies only, sensitive names filtered.
            'data_collection' => [
                'user_info' => false,
                'cookies' => ['mode' => 'off'],
                // The SDK's deny list hides a parameter by name (token, key, ...) and sends the
                // rest, so a secret under any other name would leave with the event's URL.
                'url_query_params' => ['mode' => 'off'],
                'http_bodies' => ['incomingRequest'],
                'gen_ai' => ['inputs' => false, 'outputs' => false],
                'database_query_data' => false,
                'queues' => false,
            ],
        ];

        // The SDK sends logs whenever its logger is used, so off means dropping them here.
        if (!$this->enableLogs) {
            $options['before_send_log'] = static fn(): null => null;
        }

        // Omitted rather than empty: Sentry files '' as a release of that name.
        if ($release !== null && $release !== '') {
            $options['release'] = $release;
        }

        return $options;
    }

    /** Host and project id, never the key, so it is safe to print. */
    public function describeDsn(): ?string
    {
        if (!$this->enabled()) {
            return null;
        }

        try {
            $parsed = Dsn::createFromString($this->dsn);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $parsed->getHost() . '/' . $parsed->getProjectId();
    }
}
