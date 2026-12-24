<?php

declare(strict_types=1);

namespace EventsInviteManager\Services\Registry;

if (!defined('ABSPATH')) exit;

/** @internal Raised by MyRegistryClient when a session-scoped request returns 404. */
final class SessionExpired extends \RuntimeException
{
}
