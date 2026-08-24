<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\MobileUser;
use App\Models\User;
use App\Services\ChatService;
use App\Services\IdentityService;
use App\Services\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ChatApiTest extends TestCase
{
    use RefreshDatabase;

    private function jwtFor(MobileUser $user): string
    {
        return auth('api')->login($user);
    }

    /**
     * A dashboard identity (the peer) and a mobile identity (the JWT caller).
     *
     * @return array{
     *     dashboard: \App\Models\ChatIdentity,
     *     mobile: \App\Models\ChatIdentity,
     *     dashboardUser: User,
     *     mobileUser: MobileUser,
     * }
     */
    private function makeIdentities(): array
    {
        $identityService = app(IdentityService::class);
        $dashboardUser = User::factory()->create();
        $mobileUser = MobileUser::factory()->create();

        return [
            'dashboard' => $identityService->forDashboardUser((int) $dashboardUser->id),
            'mobile' => $identityService->forMobileUser((int) $mobileUser->id),
            'dashboardUser' => $dashboardUser,
            'mobileUser' => $mobileUser,
        ];
    }

    public function test_direct_conversation_is_created_and_reused(): void
    {
        $data = $this->makeIdentities();

        $response = $this->postJson('/api/conversations', [
            'type' => 'direct',
            'participant_identity_id' => $data['dashboard']->id,
        ], ['Authorization' => 'Bearer ' . $this->jwtFor($data['mobileUser'])]);

        $response->assertStatus(201)->assertJsonPath('data.type', 'direct');

        // Second attempt returns the same conversation (no duplicates).
        $this->postJson('/api/conversations', [
            'type' => 'direct',
            'participant_identity_id' => $data['dashboard']->id,
        ], ['Authorization' => 'Bearer ' . $this->jwtFor($data['mobileUser'])])
            ->assertStatus(201)
            ->assertJsonPath('data.id', $response->json('data.id'));
    }

    public function test_send_text_message_and_list_history(): void
    {
        $data = $this->makeIdentities();
        $conversation = app(ChatService::class)
            ->findOrCreateDirect($data['dashboard'], $data['mobile']);

        $send = $this->postJson('/api/conversations/' . $conversation->id . '/messages', [
            'body' => 'Hello from mobile!',
        ], ['Authorization' => 'Bearer ' . $this->jwtFor($data['mobileUser'])]);

        $send->assertStatus(201)
            ->assertJsonPath('data.body', 'Hello from mobile!')
            ->assertJsonPath('data.type', 'text')
            ->assertJsonPath('data.status', 'sent');

        $this->getJson('/api/conversations/' . $conversation->id . '/messages', [
            'Authorization' => 'Bearer ' . $this->jwtFor($data['mobileUser']),
        ])->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_message_requires_text_or_file(): void
    {
        $data = $this->makeIdentities();
        $conversation = app(ChatService::class)
            ->findOrCreateDirect($data['dashboard'], $data['mobile']);

        $this->postJson('/api/conversations/' . $conversation->id . '/messages', [], [
            'Authorization' => 'Bearer ' . $this->jwtFor($data['mobileUser']),
        ])->assertStatus(422);
    }

    public function test_attachments_are_stored_and_linked(): void
    {
        Storage::fake('public');
        $data = $this->makeIdentities();
        $conversation = app(ChatService::class)
            ->findOrCreateDirect($data['dashboard'], $data['mobile']);

        $file = UploadedFile::fake()->create('invoice.pdf', 100, 'application/pdf');

        $response = $this->postJson('/api/conversations/' . $conversation->id . '/messages', [
            'body' => 'Here is the invoice',
            'files' => [$file],
        ], ['Authorization' => 'Bearer ' . $this->jwtFor($data['mobileUser'])]);

        $response->assertStatus(201)->assertJsonPath('data.type', 'file');

        $message = Message::query()->where('conversation_id', $conversation->id)->firstOrFail();
        $this->assertCount(1, $message->attachments);
        $this->assertSame('invoice.pdf', $message->attachments->first()->original_name);

        Storage::disk('public')->assertExists($message->attachments->first()->file_path);
    }

    public function test_attachment_validation_rejects_more_than_five_files_and_oversized(): void
    {
        $data = $this->makeIdentities();
        $conversation = app(ChatService::class)
            ->findOrCreateDirect($data['dashboard'], $data['mobile']);

        $files = [];
        for ($i = 0; $i < 6; $i++) {
            $files[] = UploadedFile::fake()->create('file-' . $i . '.txt', 10);
        }

        $this->postJson('/api/conversations/' . $conversation->id . '/messages', [
            'files' => $files,
        ], ['Authorization' => 'Bearer ' . $this->jwtFor($data['mobileUser'])])
            ->assertStatus(422);

        $tooBig = UploadedFile::fake()->create('huge.bin', 26 * 1024); // 26 MB
        $this->postJson('/api/conversations/' . $conversation->id . '/messages', [
            'files' => [$tooBig],
        ], ['Authorization' => 'Bearer ' . $this->jwtFor($data['mobileUser'])])
            ->assertStatus(422);
    }

    public function test_read_receipts_flow_sent_to_read(): void
    {
        $data = $this->makeIdentities();
        $conversation = app(ChatService::class)
            ->findOrCreateDirect($data['dashboard'], $data['mobile']);

        /** @var Message $message */
        $message = app(MessageService::class)
            ->send($data['dashboard'], $conversation, 'read me');

        $this->assertSame('sent', $message->status);

        $this->postJson('/api/conversations/' . $conversation->id . '/read', [], [
            'Authorization' => 'Bearer ' . $this->jwtFor($data['mobileUser']),
        ])->assertOk();

        $message->refresh();
        $this->assertSame('read', $message->status);
    }

    public function test_group_conversation_with_mixed_participants(): void
    {
        $data = $this->makeIdentities();

        // A second mobile identity to make a true mixed group:
        // creator (mobile) + dashboard peer + second mobile user.
        $mobile2 = MobileUser::factory()->create();
        $mobile2Identity = app(IdentityService::class)->forMobileUser((int) $mobile2->id);

        $response = $this->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Squad',
            'participant_identity_ids' => [$data['dashboard']->id, $mobile2Identity->id],
        ], ['Authorization' => 'Bearer ' . $this->jwtFor($data['mobileUser'])]);

        $response->assertStatus(201)->assertJsonPath('data.type', 'group');
        $conversation = Conversation::query()->findOrFail((int) $response->json('data.id'));

        // Creator (mobile) + dashboard + second mobile = 3 active participants.
        $this->assertCount(3, $conversation->activeParticipants);
    }

    public function test_conversation_list_shows_unread_count_and_last_message(): void
    {
        $data = $this->makeIdentities();
        $chat = app(ChatService::class);
        $conversation = $chat->findOrCreateDirect($data['dashboard'], $data['mobile']);

        app(MessageService::class)->send($data['dashboard'], $conversation, 'unread for you');

        $response = $this->getJson('/api/conversations', [
            'Authorization' => 'Bearer ' . $this->jwtFor($data['mobileUser']),
        ]);

        $response->assertOk()->assertJsonPath('data.0.unread_count', 1);
        $this->assertSame('unread for you', $response->json('data.0.last_message.body'));
    }

    public function test_participants_cannot_send_to_conversation_they_are_not_in(): void
    {
        $data = $this->makeIdentities();
        $outsider = MobileUser::factory()->create();
        $conversation = app(ChatService::class)
            ->findOrCreateDirect($data['dashboard'], $data['mobile']);

        $this->postJson('/api/conversations/' . $conversation->id . '/messages', [
            'body' => 'intruder',
        ], ['Authorization' => 'Bearer ' . $this->jwtFor($outsider)])
            ->assertStatus(403);
    }
}