<?php

namespace Tests\Feature\Payments;

use Stripe\HttpClient\ClientInterface;

final class StripeTransport implements ClientInterface
{
    public array $params = [];
    public array $headers = [];
    public array $legacy = [];
    public int $lookups = 0;
    public bool $live = true;

    public function request($method, $absUrl, $headers, $params, $hasFile)
    {
        $path = parse_url($absUrl, PHP_URL_PATH);
        if ($path === '/v1/checkout/sessions' && $method === 'post') {
            $this->params = $params;
            $this->headers = $headers;
            $body = [
                'object' => 'checkout.session', 'id' => 'cs_fixture',
                'livemode' => $this->live, 'url' => 'https://example.test/pay',
            ];
        } elseif ($path === '/v1/payment_intents/pi_fixture' && $method === 'get') {
            $this->lookups++;
            $body = ['object' => 'payment_intent', 'id' => 'pi_fixture', 'metadata' => $this->legacy];
        } else {
            throw new \LogicException('Unexpected Stripe request');
        }
        return [json_encode($body, JSON_THROW_ON_ERROR), 200, []];
    }
}
