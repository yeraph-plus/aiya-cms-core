<?php

declare(strict_types=1);

namespace Aiya\Core\Api\Rest;

use Aiya\Core\Api\Contract\Contract;
use Aiya\Core\Domain\Poll\PollService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Public poll endpoints of the versioned API. The read is open to every
 * viewer — a poll is part of the body's published content and guests
 * watch the tally; the vote write is login-only (the 2026-09-17
 * interaction policy, the same gate the content like and rating sit
 * behind) and rate-limited per account.
 */
final class PollController
{
    public function __construct(private PollService $polls, private RateLimiter $limiter)
    {
    }

    public function registerRoutes(): void
    {
        register_rest_route(Contract::API_NAMESPACE, '/polls/(?P<id>\d+)', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => fn (WP_REST_Request $request): WP_REST_Response|WP_Error => $this->read($request),
            'permission_callback' => '__return_true',
            'args' => ['id' => ['type' => 'integer', 'minimum' => 1]],
        ]);

        register_rest_route(Contract::API_NAMESPACE, '/polls/(?P<id>\d+)/vote', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $request): WP_REST_Response|WP_Error => $this->vote($request),
            'permission_callback' => '__return_true',
            'args' => [
                'id' => ['type' => 'integer', 'minimum' => 1],
                // The ballot: one option id per choice (a multi-select poll
                // carries several, an empty list withdraws). A required,
                // typed array so a missing or malformed ballot never
                // reaches the service as a silent zero-vote.
                'value' => [
                    'type' => 'array',
                    'required' => true,
                    'items' => ['type' => 'integer'],
                ],
            ],
        ]);
    }

    /** @return WP_REST_Response|WP_Error */
    private function read(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $result = $this->polls->results(absint((string) $request['id']), (int) get_current_user_id());
        if ($result === null) {
            return new WP_Error('aiya_not_found', __('This poll does not exist.', 'aiya-core'), ['status' => 404]);
        }

        return Envelope::payload($result->toArray());
    }

    /** @return WP_REST_Response|WP_Error */
    private function vote(WP_REST_Request $request): WP_Error|WP_REST_Response
    {
        $guest = RestGuard::guestError();
        if ($guest !== null) {
            return $guest;
        }

        if (!$this->limiter->hitFor('poll_vote', (int) get_current_user_id(), 30, 60)) {
            return RestGuard::rateLimited();
        }

        $value = $request['value'];
        $optionIds = is_array($value)
            ? array_values(array_filter(array_map(
                static fn (mixed $item): int => is_numeric((string) $item) ? (int) (float) (string) $item : 0,
                array_values($value)
            ), static fn (int $id): bool => $id > 0))
            : [];

        $result = $this->polls->vote(absint((string) $request['id']), (int) get_current_user_id(), $optionIds);
        if (is_wp_error($result)) {
            return $result;
        }

        return Envelope::payload($result->toArray());
    }
}
