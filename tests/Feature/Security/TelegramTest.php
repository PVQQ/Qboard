<?php

namespace Tests\Feature\Security;

use App\Jobs\SendEmailJob;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\AuthService;
use App\Services\Plugin\PluginManager;
use App\Services\TelegramService;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '999:SECRET-BOT-TOKEN';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests()->fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => 'bot']]),
        ]);
        admin_setting(['telegram_bot_token' => self::TOKEN]);
        $manager = app(PluginManager::class);
        $manager->install('telegram');
        $manager->enable('telegram');
        $manager->initializeEnabledPlugins();
        Queue::fake();
    }

    private function account(string $name, array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => "$name@example.test", 'password' => 'fixture',
            'uuid' => fake()->uuid(), 'token' => fake()->md5(),
        ]);
    }

    private function replyFrom(int $chat, Ticket $ticket): void
    {
        $this->postJson('/api/v1/guest/telegram/webhook?access_token=' . md5(self::TOKEN), ['message' => [
            'message_id' => 2, 'text' => 'An answer', 'chat' => ['id' => $chat, 'type' => 'private'],
            'reply_to_message' => ['text' => "📮 工单提醒 #{$ticket->id}"],
        ]])->assertOk();
    }

    public function test_only_staff_can_answer_tickets_from_telegram(): void
    {
        $ticket = (new TicketService())->createTicket($this->account('customer')->id, 'Help', 1, 'Hello');
        // This administrator also bound an ordinary account to the same chat.
        $this->account('member', ['telegram_id' => 501]);
        $this->account('admin', ['telegram_id' => 501, 'is_admin' => 1]);
        $this->account('outsider', ['telegram_id' => 502]);
        $this->account('former', ['telegram_id' => 503, 'is_staff' => 1, 'banned' => 1]);
        $staff = $this->account('staff', ['telegram_id' => 504, 'is_staff' => 1]);

        foreach ([502, 503, 999] as $chat) {
            $this->replyFrom($chat, $ticket);
            $this->assertSame(1, TicketMessage::count());
        }
        Queue::assertNotPushed(SendEmailJob::class);
        $this->assertSame(Ticket::REPLY_STATUS_WAITING, (int) $ticket->fresh()->reply_status);

        $this->replyFrom(501, $ticket);
        $this->replyFrom(504, $ticket);
        $this->assertSame(3, TicketMessage::count());
        $this->assertSame($staff->id, (int) $ticket->fresh()->last_reply_user_id);
        $this->assertSame(Ticket::REPLY_STATUS_REPLIED, (int) $ticket->fresh()->reply_status);
    }

    public function test_the_webhook_is_closed_until_a_bot_token_is_set(): void
    {
        $url = '/api/v1/guest/telegram/webhook?access_token';
        $this->postJson("$url=" . md5(self::TOKEN), [])->assertOk();
        $this->postJson("{$url}[]=" . md5(self::TOKEN), [])->assertUnauthorized();
        admin_setting(['telegram_bot_token' => '']);
        $this->postJson("$url=" . md5(''), [])->assertUnauthorized();
    }

    public function test_connection_errors_do_not_reveal_the_bot_token(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new ConnectionException(
            'cURL error 28: Timed out for https://api.telegram.org/bot' . self::TOKEN . '/getMe'
        ));
        $logged = '';
        Log::shouldReceive('error')->andReturnUsing(function (string $message, array $context) use (&$logged) {
            $logged .= json_encode($context);
        });
        $headers = ['Authorization' => (new AuthService($this->account('member')))->generateAuthData()['auth_data']];
        $response = $this->getJson('/api/v1/user/telegram/getBotInfo', $headers)->assertStatus(400);
        rescue(fn () => (new TelegramService())->setWebhook('https://panel.example.test?access_token=' . md5(self::TOKEN)), report: false);

        $this->assertStringContainsString('cURL error 28', $response->json('message'));
        $this->assertStringContainsString('cURL error 28', $logged);
        $this->assertStringNotContainsString('SECRET', $response->getContent() . $logged);
        $this->assertStringNotContainsString(md5(self::TOKEN), $logged);
    }
}
