<?php

declare(strict_types=1);

namespace EventsInviteManager\Services;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Models\Event;
use EventsInviteManager\Models\RsvpArrival;
use EventsInviteManager\Models\RsvpStay;

/**
 * Builds the RsvpBundle for a confirmation code: the code's own event and
 * every direct child it may act on, each authorised exactly as the single
 * event endpoints authorise it (RelatedEventAccessResolver), and each with
 * its own RsvpFlowResult.
 *
 * Read-only: never creates or repairs data.
 */
final class RsvpBundleResolver
{
    private RsvpFlowResolver $flowResolver;
    private RelatedEventAccessResolver $accessResolver;

    public function __construct(?RsvpFlowResolver $flowResolver = null, ?RelatedEventAccessResolver $accessResolver = null)
    {
        $this->flowResolver   = $flowResolver ?? new RsvpFlowResolver();
        $this->accessResolver = $accessResolver ?? new RelatedEventAccessResolver();
    }

    /**
     * @param string $code Confirmation code.
     * @return RsvpBundle|null Null when the code doesn't resolve.
     */
    public function resolve(string $code): ?RsvpBundle
    {
        $code = trim($code);

        if ($code === '') {
            return null;
        }

        $root = $this->accessResolver->resolve($code, null);

        if (!$root->success || $root->event === null || $root->group === null) {
            return null;
        }

        $entries = [[
            'event'   => $root->event,
            'group'   => $root->group,
            'flow'    => $this->flowResolver->resolveFor($root->event, $root->group, $code),
            'is_root' => true,
        ]];
        $unavailable = [];

        // Only one hierarchy level exists, and only a parent has children.
        if ($root->event->parentEventId === null) {
            foreach (Event::childrenOf($root->event->id) as $child) {
                $access = $this->accessResolver->resolve($code, $child->id);

                if (!$access->success || $access->event === null || $access->group === null) {
                    if ($access->reason === RelatedEventAccessResult::REASON_SYNC_INCOMPLETE) {
                        $unavailable[] = $child;
                    }
                    continue;
                }

                $entries[] = [
                    'event'   => $access->event,
                    'group'   => $access->group,
                    'flow'    => $this->flowResolver->resolveFor($access->event, $access->group, $code),
                    'is_root' => false,
                ];
            }
        }

        return new RsvpBundle(
            code:        $code,
            rootEvent:   $root->event,
            rootGroup:   $root->group,
            entries:     $entries,
            unavailable: $unavailable,
            arrivals:    RsvpArrival::forGroup($root->group->id),
            stays:       RsvpStay::forGroup($root->group->id),
        );
    }

    /**
     * Convenience for routing code: whether the code's whole invitation is
     * complete. False for unknown codes.
     */
    public function isComplete(string $code): bool
    {
        return $this->resolve($code)?->isComplete() ?? false;
    }
}
