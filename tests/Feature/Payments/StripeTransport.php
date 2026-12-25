<?php

namespace Tests\Feature\Payments;

use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;

final class StripeTransport implements ClientInterface
{
    public array $params = [];
    public array $headers = [];
    public array $legacy = [];
    public int $lookups = 0;
    public bool $live = true;

    /** Every session Stripe knows, by ID. A repeated idempotency key returns the same one. */
    public array $sessions = [];
    public string $latest = 'cs_fixture';
    public string $intent = 'processing';
    /** HTTP status for lookups. Zero means the connection failed. */
    public ?int $outage = null;
    /** @var string[] */
    public array $calls = [];

    public function finish(string $payment = 'unpaid', ?string $id = null): void
    {
        $id ??= $this->latest;
        $this->sessions[$id] = ['status' => 'complete', 'payment_status' => $payment] + $this->sessions[$id];
    }

    public function status(string $id = 'cs_fixture'): string
    {
        return $this->sessions[$id]['status'];
    }

    public function request($method, $absUrl, $headers, $params, $hasFile)
    {
        $path = parse_url($absUrl, PHP_URL_PATH);
        if ($path === '/v1/checkout/sessions' && $method === 'post') {
            return $this->reply($this->create($params, $headers) + ['url' => 'https://example.test/pay']);
        }

        $this->calls[] = $method . ' ' . basename($path);
        if ($this->outage === 0) {
            throw new ApiConnectionException('offline');
        }
        if ($this->outage === 502) {
            return ['<html>Bad gateway</html>', 502, []];
        }
        if ($this->outage) {
            return $this->reply(['error' => ['message' => 'refused']], $this->outage);
        }

        if ($path === '/v1/payment_intents/pi_fixture' && $method === 'get') {
            $this->lookups++;
            return $this->reply([
                'object' => 'payment_intent', 'id' => 'pi_fixture',
                'metadata' => $this->legacy, 'status' => $this->intent,
            ]);
        }
        if (!preg_match('~^/v1/checkout/sessions/(\w+)(/expire)?$~', $path, $match)
            || $method !== (isset($match[2]) ? 'post' : 'get')) {
            throw new \LogicException('Unexpected Stripe request');
        }
        $id = $match[1];
        if (!isset($this->sessions[$id])) {
            return $this->reply(['error' => ['message' => 'No such session']], 404);
        }
        if (isset($match[2])) {
            if ($this->status($id) !== 'open') {
                return $this->reply(['error' => ['message' => 'not open']], 400);
            }
            $this->sessions[$id]['status'] = 'expired';
        }
        return $this->reply($this->sessions[$id]);
    }

    private function create(array $params, array $headers): array
    {
        $this->params = $params;
        $this->headers = $headers;
        $key = $params['metadata']['attempt'];
        foreach ($this->sessions as $id => $session) {
            if (($session['metadata']['attempt'] ?? null) === $key) {
                return $this->sessions[$this->latest = $id];
            }
        }
        $price = $params['line_items'][0]['price_data'];
        $this->latest = 'cs_fixture' . (count($this->sessions) ? count($this->sessions) + 1 : '');
        return $this->sessions[$this->latest] = [
            'object' => 'checkout.session', 'id' => $this->latest, 'mode' => 'payment',
            'status' => 'open', 'payment_status' => 'unpaid', 'livemode' => $this->live,
            'amount_total' => $price['unit_amount'], 'currency' => $price['currency'],
            'payment_intent' => 'pi_fixture', 'client_reference_id' => $params['client_reference_id'],
            'metadata' => $params['metadata'],
        ];
    }

    private function reply(array $body, int $status = 200): array
    {
        return [json_encode($body, JSON_THROW_ON_ERROR), $status, []];
    }
}
