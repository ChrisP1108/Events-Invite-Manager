<?php

declare(strict_types=1);

namespace EventsInviteManager\Api;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Models\Event;
use EventsInviteManager\Models\Newsletter;
use EventsInviteManager\Services\Registry\RegistryService;
use EventsInviteManager\Services\RsvpFlowResult;
use WP_REST_Request;
use WP_REST_Response;

class DashboardController extends AbstractApiController
{
    /**
     * Handles GET /eim/v1/dashboard.
     *
     * Returns all upcoming events the invitation group is registered for, along
     * with RSVP details and published newsletters for each. Requires the whole
     * invitation — the parent and every child event — to be complete
     * (RsvpBundle::isComplete()). Newsletters and the registry follow
     * eventFlowAllowsGuestContent().
     */
    public function handleDashboard(WP_REST_Request $request): WP_REST_Response
    {
        $code   = trim((string) $request->get_param('confirmation_code'));
        $result = $this->resolver->resolve($code);

        if (!$result->success) {
            return new WP_REST_Response(
                ['success' => false, 'message' => $result->message],
                404
            );
        }

        if ($result->event === null || $result->group === null) {
            return new WP_REST_Response(['success' => false, 'message' => 'Event or invitation group not found.'], 404);
        }

        // The whole invitation (parent and child events) must be complete,
        // not just the parent — the same rule as the QR redirect and the theme.
        if (($incomplete = $this->incompleteInvitationResponse($code, 'accessing the dashboard')) !== null) {
            return $incomplete;
        }

        // Pass requireAttendingMembers: false so every invited event appears on the
        // dashboard, not just ones with at least one attending member. This covers
        // pending invitations, fully declined events, and incomplete RSVP flows.
        $entries    = $this->registeredDashboardEntries($result, $code, false, false);
        $events     = [];
        $registries = [];

        foreach ($entries as $entry) {
            $flow        = $entry['flow'];
            $event       = $entry['event'];
            $targetCode  = $entry['code'];
            $contentAllowed = $this->eventFlowAllowsGuestContent($flow);
            $newsletters    = $contentAllowed
                ? Newsletter::publishedForEvent($event->id)
                : [];
            $registry       = $contentAllowed
                ? $this->registryPayloadForEvent($event, $entry['group'])
                : $this->emptyRegistryPayload();

            if ($contentAllowed) {
                $registries[] = $registry;
            }

            $events[] = [
                'event_id'            => $event->id,
                'confirmation_code'   => $targetCode,
                'invitation_group_id' => $entry['group']->id,
                'next_action'       => $flow->nextAction,
                'is_complete'       => $flow->nextAction === RsvpFlowResult::ACTION_DASHBOARD_REDIRECT,
                'requires_lodging'  => $flow->requiresLodging,
                'requires_food'     => $flow->requiresFood,
                'requires_beverage' => $flow->requiresBeverage,
                'dashboard_url'     => $flow->dashboardUrl,
                'edit_rsvp_url'     => $this->buildRsvpEditUrl($event, $targetCode),
                'event'             => $this->dashboardEventPayload($event),
                'rsvp'              => $this->rsvpSummaryPayload($flow, $targetCode),
                'registry'          => $registry,
                'newsletters'       => array_map(
                    fn(Newsletter $nl): array => $this->newsletterSummaryPayload($nl),
                    $newsletters
                ),
                'child_events'      => $event->parentEventId === null
                    ? array_map(static fn(Event $child): array => [
                        'event_id' => $child->id,
                        'name'     => $child->name,
                        'date'     => $child->formattedDateTimeRange(),
                    ], Event::childrenOf($event->id))
                    : [],
            ];
        }

        return new WP_REST_Response([
            'success'       => true,
            'dashboard_url' => $result->dashboardUrl,
            'bundle'        => $this->bundleSummaryPayload($code),
            'events'        => $events,
            // Every content-allowed event's registry combined (stored snapshots only).
            'registry'      => RegistryService::combine($registries),
        ], 200);
    }
}
