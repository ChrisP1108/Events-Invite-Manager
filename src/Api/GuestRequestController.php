<?php

declare(strict_types=1);

namespace EventsInviteManager\Api;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Models\ConnectionGroup;
use EventsInviteManager\Models\RequestedInviteeAddOn;
use EventsInviteManager\Services\GuestRequestAnswers;
use EventsInviteManager\Services\GuestRequestNotice;
use EventsInviteManager\Services\GuestRequestPhoto;
use EventsInviteManager\Services\GuestText;
use EventsInviteManager\Services\RsvpBundle;
use EventsInviteManager\Services\RsvpBundleResolver;
use EventsInviteManager\Services\RsvpBundleWriter;
use EventsInviteManager\Services\RsvpFlowResolver;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Additional guest requests: an invitation asks for one more person, with
 * that person's RSVP answers, and an admin approves or denies it.
 *
 *   GET  /eim/v1/request-guest?confirmation_code=
 *   POST /eim/v1/request-guest
 *   POST /eim/v1/request-guest/cancel        { confirmation_code, request_id }
 *
 * POST /request-guest body: `first_name`, `last_name`, optional `email`,
 * contact fields (CONTACT_FIELDS), `photo` (a data URL, see
 * GuestRequestPhoto) and `notes` (to the hosts), plus the guest's answers as
 * `events`, `arrivals` and `stays` in POST /rsvp-bundle's shape. The `form`
 * in GET is a /rsvp-bundle body for that one person, whose invitee ID is
 * GuestRequestAnswers::PLACEHOLDER_ID; the answers use the same ID.
 *
 * A request can be sent when the invitation allows it (a switch per
 * invitation, on by default), its RSVPs are open, everyone already on it has
 * answered, and no other request of theirs is waiting. Every response
 * carries the current state, so the page can be redrawn from it.
 */
class GuestRequestController extends AbstractApiController
{
    public const REASON_DISABLED   = 'disabled';
    public const REASON_NOT_OPEN   = 'not_open';
    public const REASON_CLOSED     = 'closed';
    public const REASON_INCOMPLETE = 'incomplete';
    public const REASON_PENDING    = 'pending';

    private const NAME_MAX  = 100;
    private const EMAIL_MAX = 255;

    /** Optional contact details, as on the admin's invitee form: what to call each, and its column size. */
    private const CONTACT_FIELDS = [
        'phone'          => ['phone number', 40],
        'street_address' => ['street address', 255],
        'city'           => ['city', 100],
        'state'          => ['state', 50],
        'zip_code'       => ['ZIP code', 20],
    ];

    /** Fewer digits than this can't be a phone number to call. */
    private const PHONE_MIN_DIGITS = 7;

    private const MAX_WRITES_PER_HOUR = 20;

    private RsvpBundleResolver $bundleResolver;
    private RsvpBundleController $bundles;
    private RsvpBundleWriter $writer;
    private GuestRequestAnswers $answers;

    public function __construct(?RsvpFlowResolver $resolver = null)
    {
        parent::__construct($resolver);
        $this->bundleResolver = new RsvpBundleResolver($this->resolver);
        $this->bundles        = new RsvpBundleController($this->resolver, $this->bundleResolver);
        $this->writer         = new RsvpBundleWriter();
        $this->answers        = new GuestRequestAnswers($this->writer);
    }

    // ── GET ──────────────────────────────────────────────────────────────────

    public function handleGetGuestRequests(WP_REST_Request $request): WP_REST_Response
    {
        $bundle = $this->bundleResolver->resolve(trim((string) $request->get_param('confirmation_code')));

        return $bundle === null
            ? $this->unknownCodeResponse()
            : new WP_REST_Response(['success' => true] + $this->statePayload($bundle), 200);
    }

    // ── POST ─────────────────────────────────────────────────────────────────

    public function handleRequestGuest(WP_REST_Request $request): WP_REST_Response
    {
        global $wpdb;

        $code   = trim((string) $request->get_param('confirmation_code'));
        $bundle = $this->bundleResolver->resolve($code);

        if ($bundle === null) {
            return $this->unknownCodeResponse();
        }

        if (($throttled = $this->throttleGuestWrite($code, 'request_guest', self::MAX_WRITES_PER_HOUR)) !== null) {
            return $throttled;
        }

        // Redrawing a photo takes a moment, so it's done before anything is locked.
        $photo = GuestRequestPhoto::read($request->get_param('photo'));

        $wpdb->query('START TRANSACTION');

        // The lock is the transaction's first statement (see
        // RsvpBundleController::handleSaveBundle()), so two requests sent at
        // once can't both find that none is waiting.
        $this->writer->lockGroups($bundle);
        $bundle = $this->bundleResolver->resolve($code);

        if ($bundle === null) {
            $wpdb->query('ROLLBACK');
            return $this->unknownCodeResponse();
        }

        $reason = $this->blockedReason($bundle);
        if ($reason !== null) {
            $wpdb->query('ROLLBACK');
            return new WP_REST_Response([
                'success' => false,
                'message' => self::reasonMessage($reason),
            ] + $this->statePayload($bundle), $reason === self::REASON_PENDING ? 409 : 422);
        }

        [$guest, $errors] = $this->readGuest($request, $bundle);
        if ($photo['error'] !== '') {
            $errors['guest.photo'] = $photo['error'];
        }

        $solo   = GuestRequestAnswers::soloBundle($bundle, firstName: $guest['first_name'], lastName: $guest['last_name']);
        $result = $this->answers->normalize($solo, [
            'events'   => $request->get_param('events'),
            'arrivals' => $request->get_param('arrivals'),
            'stays'    => $request->get_param('stays'),
        ]);
        $errors += $result['errors'];

        if ($errors !== []) {
            $wpdb->query('ROLLBACK');
            return $this->validationErrorResponse($errors);
        }

        if ($photo['jpeg'] !== '') {
            $guest['image_attachment_id'] = GuestRequestPhoto::store($photo['jpeg'], trim($guest['first_name'] . ' ' . $guest['last_name']));

            if ($guest['image_attachment_id'] === 0) {
                $wpdb->query('ROLLBACK');
                return $this->validationErrorResponse(['guest.photo' => 'We couldn\'t save this photo. Try another one, or remove it and send your request without one.']);
            }
        }

        $id = RequestedInviteeAddOn::create($guest + [
            'connection_group_id' => ConnectionGroup::forInvitationGroup($bundle->rootGroup)?->id ?? 0,
            'event_id'            => $bundle->rootEvent->id,
            'invitation_group_id' => $bundle->rootGroup->id,
            'answers'             => $result['answers'],
        ]);

        if ($id === false || $wpdb->query('COMMIT') === false) {
            // Before the rollback takes its database row away, so its files go too.
            wp_delete_attachment($guest['image_attachment_id'] ?? 0, true);
            $wpdb->query('ROLLBACK');
            return new WP_REST_Response(
                ['success' => false, 'message' => 'Failed to submit guest request. Please try again.'],
                500
            );
        }

        // After the commit, and never a reason to fail: the request is saved
        // and listed in the admin whether or not the email goes out.
        $saved = RequestedInviteeAddOn::find($id);
        if ($saved !== null) {
            GuestRequestNotice::send($saved, $bundle);
        }

        return new WP_REST_Response(['success' => true, 'request_id' => $id] + $this->statePayload($bundle), 201);
    }

    public function handleCancelGuestRequest(WP_REST_Request $request): WP_REST_Response
    {
        $code   = trim((string) $request->get_param('confirmation_code'));
        $bundle = $this->bundleResolver->resolve($code);

        if ($bundle === null) {
            return $this->unknownCodeResponse();
        }

        if (($throttled = $this->throttleGuestWrite($code, 'request_guest', self::MAX_WRITES_PER_HOUR)) !== null) {
            return $throttled;
        }

        if (!RequestedInviteeAddOn::cancel((int) $request->get_param('request_id'), $bundle->rootGroup->id)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => 'This request is no longer waiting, so it can\'t be cancelled.',
            ] + $this->statePayload($bundle), 409);
        }

        return new WP_REST_Response(['success' => true] + $this->statePayload($bundle), 200);
    }

    // ── Rules ────────────────────────────────────────────────────────────────

    /** Why this invitation can't send a request right now, or null when it can. */
    private function blockedReason(RsvpBundle $bundle): ?string
    {
        $root = $bundle->rootFlow();

        return match (true) {
            !$bundle->rootGroup->allowGuestRequests => self::REASON_DISABLED,
            $root->rsvpStartPending                 => self::REASON_NOT_OPEN,
            $root->rsvpDeadlinePassed               => self::REASON_CLOSED,
            $this->hasPending($bundle)              => self::REASON_PENDING,
            !$bundle->isComplete()                  => self::REASON_INCOMPLETE,
            default                                 => null,
        };
    }

    private function hasPending(RsvpBundle $bundle): bool
    {
        foreach (RequestedInviteeAddOn::listForInvitation($bundle->rootGroup->id) as $existing) {
            if ($existing->isPending()) {
                return true;
            }
        }

        return false;
    }

    private static function reasonMessage(string $reason): string
    {
        return match ($reason) {
            self::REASON_DISABLED   => 'Additional guests can\'t be requested for this invitation.',
            self::REASON_NOT_OPEN   => 'RSVPs for this invitation are not open yet.',
            self::REASON_CLOSED     => 'RSVPs have closed, so additional guests can no longer be requested.',
            self::REASON_INCOMPLETE => 'Please finish your own RSVP first, then request an additional guest.',
            default                 => 'You already have a request waiting for an answer.',
        };
    }

    /**
     * The requested person's own details, cleaned, with any problems keyed
     * `guest.{field}` (`rsvp_notes` for the note, as in POST /rsvp-bundle).
     *
     * @return array{0: array<string,string>, 1: array<string,string>}
     */
    private function readGuest(WP_REST_Request $request, RsvpBundle $bundle): array
    {
        $line   = static fn(string $field): string => (string) preg_replace('/\s+/u', ' ', GuestText::clean($request->get_param($field)));
        $errors = [];
        $guest  = [
            'first_name' => $line('first_name'),
            'last_name'  => $line('last_name'),
            'email'      => strtolower($line('email')),
            'notes'      => GuestText::clean($request->get_param('notes')),
        ];

        foreach (['first_name' => 'first name', 'last_name' => 'last name'] as $field => $label) {
            if ($guest[$field] === '') {
                $errors['guest.' . $field] = sprintf('Enter this guest\'s %s.', $label);
            } elseif (mb_strlen($guest[$field]) > self::NAME_MAX) {
                $errors['guest.' . $field] = sprintf('Please keep the %s under %d characters.', $label, self::NAME_MAX);
            }
        }

        if ($guest['email'] !== '' && (mb_strlen($guest['email']) > self::EMAIL_MAX || !is_email($guest['email']))) {
            $errors['guest.email'] = 'Enter a valid email address, or leave it blank.';
        }

        foreach (self::CONTACT_FIELDS as $field => [$label, $max]) {
            $guest[$field] = $line($field);

            if (mb_strlen($guest[$field]) > $max) {
                $errors['guest.' . $field] = sprintf('Please keep the %s under %d characters.', $label, $max);
            }
        }

        if ($guest['phone'] !== '' && preg_match_all('/\p{Nd}/u', $guest['phone']) < self::PHONE_MIN_DIGITS) {
            $errors['guest.phone'] = 'Enter a full phone number, or leave it blank.';
        }

        if (mb_strlen($guest['notes']) > self::RSVP_NOTES_MAX) {
            $errors['rsvp_notes'] = sprintf('Your note can be at most %d characters.', self::RSVP_NOTES_MAX);
        }

        $name = mb_strtolower($guest['first_name'] . ' ' . $guest['last_name']);
        foreach ($bundle->members() as $member) {
            if ($errors === [] && mb_strtolower(trim($member->firstName . ' ' . $member->lastName)) === $name) {
                $errors['guest.first_name'] = 'This person is already on your invitation.';
            }
            // Only this invitation's own addresses are compared: saying that an
            // address belongs to another guest would reveal who is invited.
            if ($guest['email'] !== '' && strtolower($member->email) === $guest['email']) {
                $errors['guest.email'] = 'This email belongs to someone already on your invitation. Use the new guest\'s own, or leave it blank.';
            }
        }

        return [$guest, $errors];
    }

    // ── Payload ──────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function statePayload(RsvpBundle $bundle): array
    {
        $reason = $this->blockedReason($bundle);
        $form   = null;

        if ($reason === null) {
            $form = $this->bundles->bundlePayload(GuestRequestAnswers::soloBundle($bundle));
            // The form's note is about this guest, not the invitation's own saved note.
            $form['invitation']['rsvp_notes']            = '';
            $form['invitation']['rsvp_notes_updated_at'] = null;
        }

        return [
            'enabled'        => $bundle->rootGroup->allowGuestRequests,
            'can_request'    => $reason === null,
            'blocked_reason' => $reason,
            'rsvp_deadline'  => $bundle->rootEvent->rsvpDeadline,
            'requests'       => array_map(static fn(RequestedInviteeAddOn $r): array => [
                'request_id' => $r->id,
                'full_name'  => $r->fullName(),
                'status'     => $r->status,
                'events'     => GuestRequestAnswers::attendingEventNames($r->answers),
                'can_cancel' => $r->isPending(),
            ], RequestedInviteeAddOn::listForInvitation($bundle->rootGroup->id)),
            'form'           => $form,
            'limits'         => ['name' => self::NAME_MAX, 'email' => self::EMAIL_MAX]
                + array_map(static fn(array $field): int => $field[1], self::CONTACT_FIELDS),
            'photos'         => GuestRequestPhoto::isAvailable(),
        ];
    }
}
