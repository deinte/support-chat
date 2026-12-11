<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Actions;

use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Jobs\AnnounceIdentifiedVisitor;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\SupportChat;
use Illuminate\Http\Request;

/**
 * The visitor's current (non-closed) conversation: by user id for identified
 * visitors, else by the visitor cookie. An identified visitor without one
 * claims the anonymous conversation their cookie points to, and staff hear
 * about it in the thread.
 *
 * A chat that belongs to an account only opens for a signed-out visitor
 * through the mailed continue link; {@see self::viaMailLink()} tells staff.
 */
final class ResolveConversation
{
    public function execute(Request $request, VisitorContext $context): ?Conversation
    {
        $token = $request->cookie(SupportChat::COOKIE);
        $token = is_string($token) && $token !== '' ? $token : null;

        if (! $context->identified()) {
            // A chat claimed by an account stays with it: signing out on a shared
            // device must not leave that account's chat behind in the bubble.
            // Only the mailed link, which proves access to the chat's mailbox, opens it.
            $continued = $request->cookie(SupportChat::CONTINUE_COOKIE);
            $continued = is_string($continued) && $continued !== '' ? $continued : null;

            return $token === null ? null : Conversation::query()
                ->where('visitor_token', $token)
                ->where(fn ($query) => $query
                    ->whereNull('user_id')
                    ->when($continued, fn ($query, string $publicId) => $query->orWhere('public_id', $publicId)))
                ->notClosed()
                ->first();
        }

        $conversation = Conversation::query()
            ->where('user_id', $context->userId)
            ->notClosed()
            ->latest('id')
            ->first();

        if ($conversation !== null || $token === null) {
            return $conversation;
        }

        $anonymous = Conversation::query()
            ->where('visitor_token', $token)
            ->whereNull('user_id')
            ->notClosed()
            ->first();

        if ($anonymous === null) {
            return null;
        }

        $this->claim($anonymous, $context);

        return $anonymous->refresh();
    }

    /**
     * The visitor signed in after starting the chat: the conversation takes their
     * account, name, email and the facts staff see about them, and the Slack
     * thread is told who it was. Conditional on `user_id` still being empty, so
     * two requests racing after the login announce it once.
     */
    private function claim(Conversation $conversation, VisitorContext $context): void
    {
        $existing = (array) $conversation->context;

        $claimed = Conversation::query()
            ->whereKey($conversation->getKey())
            ->whereNull('user_id')
            ->update([
                'user_id' => $context->userId,
                'name' => $context->name ?? $conversation->name,
                'email' => $context->email ?? $conversation->email,
                'context' => json_encode(array_filter([
                    ...$existing,
                    'facts' => [...(array) ($existing['facts'] ?? []), ...$context->facts],
                    'admin_url' => $context->adminUrl ?? ($existing['admin_url'] ?? null),
                    'avatar_url' => $context->avatarUrl ?? ($existing['avatar_url'] ?? null),
                ], fn ($value) => $value !== null && $value !== [])),
            ]);

        if ($claimed === 1) {
            AnnounceIdentifiedVisitor::dispatch($conversation->id);
        }
    }

    /**
     * The visitor writes in a chat that belongs to an account without being
     * signed in to it: only possible through the mailed continue link.
     */
    public static function viaMailLink(Conversation $conversation, VisitorContext $context): bool
    {
        return $conversation->user_id !== null && ! $context->identified();
    }
}
