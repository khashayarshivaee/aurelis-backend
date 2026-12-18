<?php

namespace App\Services\Instagram;

use App\Events\InstagramMessageReceived;
use App\Models\InstagramAccount;
use Carbon\CarbonImmutable;

final class WebhookMessage
{
    public function __construct(private MessagingClient $client, private InboxStore $store) {}

    public function resolve(InstagramAccount $account, string $peer): array
    {
        $threads = $account->conversations()->whereHas('contact', fn ($q) => $q->where([
            'participant_id' => $peer, 'instagram_account_id' => $account->id,
            'instagram_user_id' => $account->instagram_user_id, 'facebook_page_id' => $account->facebook_page_id ?? '',
        ]))->limit(2)->get();
        if ($threads->count() === 1) {
            return ['id' => $threads->first()->external_id, 'participants' => ['data' => [['id' => $account->instagram_user_id], ['id' => $peer]]]];
        }
        $row = $this->client->participantConversation($account, $peer);
        if ($this->store->participant($account, $row)['id'] !== $peer) {
            throw new VerificationFailed('account_mismatch', 'Participant mismatch.');
        }
        MessagingClient::identifier($row['id'] ?? null);

        return $row;
    }

    public function save(InstagramAccount $a, array $conversation, #[\SensitiveParameter] array $payload, CarbonImmutable $time): void
    {
        $peer = $payload['peer'];
        $outgoing = $payload['out'];
        $source = $payload['message'];
        $mid = MessagingClient::identifier($source['mid']);
        $hash = hash('sha256', $mid);
        $thread = $a->conversations()->where('external_hash', hash('sha256', $conversation['id']))->first();
        $existing = $thread?->messages()->where('external_hash', $hash)->first();
        if ($existing) {
            if ($existing->direction !== ($outgoing ? 'outgoing' : 'incoming') || $thread->contact->participant_id !== $peer) {
                throw new VerificationFailed('account_mismatch', 'Message identity mismatch.');
            }
            if ($outgoing) {
                InboxReplies::reconcile($existing);
            }

            return;
        }

        $message = [
            'id' => $mid, 'created_time' => $time->timestamp,
            'from' => ['id' => $outgoing ? $a->instagram_user_id : $peer],
            'to' => ['data' => [['id' => $outgoing ? $peer : $a->instagram_user_id]]],
            'message' => $source['text'] ?? null, 'is_unsupported' => ! empty($source['is_unsupported']),
        ];
        $story = $source['reply_to']['story'] ?? null;
        if (is_array($story)) {
            $message['story'] = ['reply' => ['id' => $story['id'] ?? null]];
        }
        foreach ($source['attachments'] ?? [] as $attachment) {
            $type = $attachment['type'] ?? '';
            $url = $attachment['payload']['url'] ?? null;
            if (in_array($type, ['image', 'video'], true)) {
                $message['attachments']['data'][] = [$type.'_data' => ['url' => $url]];
            } elseif ($type === 'audio') {
                // The Inbox represents non-previewable attachments as files.
                $message['attachments']['data'][] = [];
            } elseif (in_array($type, ['share', 'ig_reel', 'reel', 'ig_post', 'ig_story', 'story_mention'], true)) {
                $message['shares']['data'][] = ['type' => $type];
            } else {
                $message['is_unsupported'] = true;
            }
        }
        $conversation['updated_time'] = $time->timestamp;
        $this->store->save($a, $conversation, [], [$message], webhook: true);
        $thread ??= $a->conversations()->where('external_hash', hash('sha256', $conversation['id']))->firstOrFail();
        $saved = $thread->messages()->where('external_hash', $hash)->firstOrFail();
        event(new InstagramMessageReceived($a->id,$thread->id,$saved->id,$saved->direction));
    }
}
