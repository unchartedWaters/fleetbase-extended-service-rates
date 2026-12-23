<?php

namespace Fleetbase\ExtendedServiceRates\Quotes;

use Fleetbase\ExtendedServiceRates\Models\Settings;
use Fleetbase\ExtendedServiceRates\Orders\QuotePricer;
use Fleetbase\ExtendedServiceRates\Orders\QuoteSink;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs the Fleet-Ops route, then adds the Extended Service Rates entry to a successful JSON answer.
 * Whatever goes wrong, the built-in answer is returned as it was. Route parameter: internal, api or rates.
 */
final class AppendExtendedQuote
{
    public const QUOTE_LIFETIME = '+1 hour';

    public function __construct(
        private readonly QuotePricer $pricer,
        private readonly QuoteSink $sink,
        private readonly RequestReader $reader,
        private readonly ResponseMerger $merger,
        private readonly LoggerInterface $log,
    ) {
    }

    public function handle(Request $request, \Closure $next, string $kind = 'internal'): mixed
    {
        $response = $next($request);
        if (!$response instanceof Response || !$response->isSuccessful() || !str_contains((string) $response->headers->get('Content-Type'), 'json')) {
            return $response;
        }

        try {
            $body = $kind === 'rates' ? $this->rates($request, (string) $response->getContent()) : $this->quoted($request, $kind, (string) $response->getContent());
            if ($body !== null) {
                $response->setContent($body);
            }
        } catch (\Throwable $e) {
            $this->log->error('Extended Service Rates quote was not added: ' . $e->getMessage(), ['exception' => $e]);
        }

        return $response;
    }

    /** The dropdown entry shows only for a company that has switched order rating on with a default profile. */
    private function rates(Request $request, string $body): ?string
    {
        $company  = $this->reader->company($request);
        $settings = $company === null ? null : Settings::of($company);
        if ($settings === null || $settings->order_rating_enabled !== true || Settings::defaultProfile($company) === null) {
            return null;
        }

        return $this->merger->withRateEntry($body);
    }

    private function quoted(Request $request, string $kind, string $body): ?string
    {
        if (!$this->merger->wants($request) || !$this->merger->fits($body) || ($subject = $this->reader->read($request)) === null) {
            return null;
        }

        $result = $this->pricer->price($subject);
        if (($result['status'] ?? null) !== 'priced') {
            if (($result['status'] ?? null) === 'failed') {
                $this->log->warning('Extended Service Rates could not price the quote request.', ['key' => $result['key'] ?? null]);
            }

            return null;
        }

        /** @var array<string, mixed> $quote */
        $quote = $result['quote'];
        $kind  = $kind === 'api' ? 'api' : 'internal';
        if (($result['batch'] ?? false) === true) {
            return $this->merger->withQuote($request, $kind, $body, self::provisional($quote, $kind));
        }
        /** @var array<string, mixed> $source */
        $source = $result['source'] ?? [];
        $uuid   = $this->sink->create($subject->company, $quote, ['profile' => $result['profile'] ?? null, 'version' => $result['version'] ?? null, 'source' => $source, 'lines' => $quote['lines'] ?? []], new \DateTimeImmutable(self::QUOTE_LIFETIME));

        return $this->merger->withQuote($request, $kind, $body, $this->sink->render($subject->company, $uuid));
    }

    /**
     * A batch customer's price is for reading only. Nothing is stored, so Fleet-Ops finds no quote to
     * buy and Ledger makes no invoice. The public API gets no id, because it rejects an unknown one.
     *
     * @param array<string, mixed> $quote
     *
     * @return array<string, mixed>
     */
    private static function provisional(array $quote, string $kind): array
    {
        /** @var list<array{name: string, billing_code: ?string, quantity: int, unit_amount: int}> $lines the engine's quote lines */
        $lines = $quote['lines'] ?? [];
        $name  = 'Extended Service Rates, billed by the period';

        return [
            'uuid'              => (string) Str::uuid(),
            'public_id'         => $kind === 'api' ? null : 'Provisional',
            'request_id'        => null,
            'amount'            => $quote['total'],
            'currency'          => $quote['currency'],
            'service_rate_name' => $name,
            'service_name'      => $name,
            'items'             => array_map(static fn (array $line): array => ['details' => $line['name'], 'amount' => $line['quantity'] * $line['unit_amount'], 'code' => $line['billing_code']], $lines),
            'meta'              => new \stdClass(),
        ];
    }
}
