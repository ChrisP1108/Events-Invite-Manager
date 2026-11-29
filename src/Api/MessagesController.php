<?php

declare(strict_types=1);

namespace EventsInviteManager\Api;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Models\EventMessage;
use EventsInviteManager\Services\RelatedEventAccessResolver;
use EventsInviteManager\Services\RelatedEventAccessResult;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Guest messaging: one conversation per invitation, shared by its parent
 * event and child events.
 *
 * The thread owner is always resolved on the server from the confirmation
 * code: the code's own (parent) event and invitation group. Nothing in the
 * request can choose another thread. Invitations with or without a
 * connection group work the same way; the connection group is only recorded
 * (and used to include pre-v48 messages) when there is one.
 *
 * `event_id` is optional. When given it must be the code's own event or one
 * of its direct children (child IDs are mapped to the parent's thread);
 * anything else is refused with 403, as before.
 */
class MessagesController extends AbstractApiController
{
    private RelatedEventAccessResolver $accessResolver;

    public function __construct(?\EventsInviteManager\Services\RsvpFlowResolver $resolver = null, ?RelatedEventAccessResolver $accessResolver = null)
    {
        parent::__construct($resolver);
        $this->accessResolver = $accessResolver ?? new RelatedEventAccessResolver();
    }

    /**
     * Handles GET /eim/v1/messages.
     */
    public function handleGetMessages(WP_REST_Request $request): WP_REST_Response
    {
        $thread = $this->resolveThread($request);

        if ($thread instanceof WP_REST_Response) {
            return $thread;
        }

        $messages = EventMessage::forThread($thread['event_id'], $thread['invitation_group_id'], $thread['connection_group_id']);

        return new WP_REST_Response([
            'success'             => true,
            'event_id'            => $thread['event_id'],
            'invitation_group_id' => $thread['invitation_group_id'],
            'connection_group_id' => $thread['connection_group_id'] > 0 ? $thread['connection_group_id'] : null,
            'max_length'          => self::MESSAGE_MAX,
            'count'               => count($messages),
            'messages'            => array_map([$this, 'messagePayload'], $messages),
        ], 200);
    }

    /**
     * Handles POST /eim/v1/messages.
     */
    public function handlePostMessage(WP_REST_Request $request): WP_REST_Response
    {
        $message = trim((string) $request->get_param('message'));

        if ($message === '') {
            return $this->validationErrorResponse(['message' => 'Message cannot be empty.']);
        }

        $thread = $this->resolveThread($request);

        if ($thread instanceof WP_REST_Response) {
            return $thread;
        }

        if (($throttled = $this->throttleGuestWrite($thread['code'], 'messages', 20)) !== null) {
            return $throttled;
        }

        // Cap message length server-side rather than relying on the TEXT column
        // (the theme's composer enforces the same limit before sending).
        $message = mb_substr($message, 0, self::MESSAGE_MAX);

        $id = EventMessage::create($thread['event_id'], $thread['connection_group_id'], $message, $thread['invitation_group_id']);

        if ($id === false) {
            return new WP_REST_Response(
                ['success' => false, 'message' => 'Failed to send message. Please try again.'],
                500
            );
        }

        $saved = EventMessage::find($id);

        return new WP_REST_Response([
            'success'    => true,
            'message_id' => $id,
            'item'       => $saved ? $this->messagePayload($saved) : null,
        ], 201);
    }

    /**
     * @return array{code: string, event_id: int, invitation_group_id: int, connection_group_id: int}|WP_REST_Response
     */
    private function resolveThread(WP_REST_Request $request): array|WP_REST_Response
    {
        $code       = trim((string) $request->get_param('confirmation_code'));
        $rawEventId = (int) ($request->get_param('event_id') ?? 0);

        $root = $this->accessResolver->resolve($code, null);

        if (!$root->success || $root->event === null || $root->group === null) {
            return new WP_REST_Response(
                ['success' => false, 'message' => 'Invalid or unrecognised confirmation code.'],
                404
            );
        }

        if ($rawEventId > 0 && $rawEventId !== $root->event->id) {
            $target = $this->accessResolver->resolve($code, $rawEventId);

            if (!$target->success && $target->reason !== RelatedEventAccessResult::REASON_SYNC_INCOMPLETE) {
                return new WP_REST_Response(
                    ['success' => false, 'message' => 'This event is not accessible via this confirmation code.'],
                    403
                );
            }
        }

        return [
            'code'                => $code,
            'event_id'            => $root->event->id,
            'invitation_group_id' => $root->group->id,
            'connection_group_id' => $this->resolveConnectionGroupId($root->group) ?? 0,
        ];
    }

    /** @return array<string,mixed> */
    private function messagePayload(EventMessage $msg): array
    {
        return [
            'id'             => $msg->id,
            'message'        => $msg->message,
            'is_read'        => (bool) $msg->isRead,
            'is_admin_reply' => (bool) $msg->isAdminReply,
            'created_at'     => $msg->createdAt,
        ];
    }
}
