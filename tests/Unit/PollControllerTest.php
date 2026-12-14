<?php

declare(strict_types=1);

namespace {
    /**
     * Test-local double for register_rest_route, the GatewayControllerTest
     * precedent (guarded: a bootstrap addition wins by load order).
     */
    if (!function_exists('register_rest_route')) {
        /** Records route registrations for the route/namespace assertions. */
        function register_rest_route(string $namespace, string $route, array $args = [], bool $override = false): bool
        {
            $GLOBALS['__aiya_test_rest_routes'][] = ['namespace' => $namespace, 'route' => $route, 'args' => $args];

            return true;
        }
    }
}

namespace Aiya\Core\Tests\Unit {

use Aiya\Core\Api\Contract\Contract;
use Aiya\Core\Api\Rest\PollController;
use Aiya\Core\Api\Rest\RateLimiter;
use Aiya\Core\Domain\Poll\PollService;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

require_once __DIR__ . '/../Fixture/RestDoubles.php';

/**
 * The poll endpoints over the real service: the read is open to every
 * viewer (a poll is published body content), the vote write is login-only
 * with the canonical 401/429 gates, a malformed ballot never reaches the
 * service, and the answer carries the envelope.
 */
final class PollControllerTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__aiya_test_rest_routes'] = [];
        $GLOBALS['__aiya_test_users'] = [7 => []];
        $GLOBALS['__aiya_test_current_user_id'] = 7;
        global $wpdb;
        $wpdb = new \wpdb();
        $wpdb->aiya_test_rows['wp_aiya_polls'] = [
            ['id' => 1, 'owner_type' => 'post', 'owner_id' => 5, 'attr_hash' => 'h', 'question' => 'Q', 'multiple' => 1, 'ends_at' => null, 'created_at' => '2026-01-01 00:00:00'],
        ];
        $wpdb->aiya_test_rows['wp_aiya_poll_options'] = [
            ['id' => 1, 'poll_id' => 1, 'label' => 'Alpha', 'sort' => 0, 'vote_count' => 0],
            ['id' => 2, 'poll_id' => 1, 'label' => 'Beta', 'sort' => 1, 'vote_count' => 0],
        ];
    }

    protected function tearDown(): void
    {
        $GLOBALS['__aiya_test_current_user_id'] = 0;
        $GLOBALS['__aiya_test_users'] = [];
        unset($GLOBALS['wpdb']);
    }

    private function controller(): PollController
    {
        return new PollController(new PollService(static fn (string $gmt): string => $gmt), new RateLimiter());
    }

    /** @param array<string, mixed> $params */
    private function call(string $method, array $params = []): mixed
    {
        $controller = $this->controller();
        $reflection = new \ReflectionMethod($controller, $method);

        return $reflection->invoke($controller, new PollRequest($params));
    }

    // ------------------------------------------------------------ routes

    public function testRoutesRegisterUnderTheVersionedNamespace(): void
    {
        if (!defined('WP_REST_Server::READABLE')) {
            self::markTestSkipped('the shared RestDoubles alias owns WP_REST_Server without method constants; route shape needs this file to load first');
        }
        $this->controller()->registerRoutes();

        $routes = $GLOBALS['__aiya_test_rest_routes'];
        self::assertCount(2, $routes);
        self::assertSame(Contract::API_NAMESPACE, $routes[0]['namespace']);
        self::assertSame('/polls/(?P<id>\d+)', $routes[0]['route']);
        self::assertSame('/polls/(?P<id>\d+)/vote', $routes[1]['route']);
        self::assertSame(WP_REST_Server::READABLE, $routes[0]['args']['methods']);
        self::assertSame(WP_REST_Server::CREATABLE, $routes[1]['args']['methods']);
        self::assertSame('__return_true', $routes[0]['args']['permission_callback']);
        self::assertTrue($routes[1]['args']['args']['value']['required'], 'a missing ballot must not silently become a zero vote');
    }

    // -------------------------------------------------------------- read

    public function testReadAnswersTheEnvelopeAndStaysOpenToGuests(): void
    {
        $GLOBALS['__aiya_test_current_user_id'] = 0;

        $response = $this->call('read', ['id' => 1]);

        self::assertInstanceOf(WP_REST_Response::class, $response);
        $body = $response->get_data();
        self::assertSame(['data', 'meta'], array_keys($body), 'the envelope promise');
        self::assertSame(1, $body['data']['id']);
        self::assertSame('Q', $body['data']['question']);
        self::assertSame([], $body['data']['viewerOptions'], 'a guest reads no viewer state');
        self::assertArrayHasKey('options', $body['data']);
        self::assertCount(2, $body['data']['options']);
    }

    public function testReadAnswersTheCanonical404ForAMissingPoll(): void
    {
        $response = $this->call('read', ['id' => 99]);

        self::assertInstanceOf(WP_Error::class, $response);
        self::assertSame('aiya_not_found', $response->get_error_code());
        self::assertSame(404, $response->get_error_data()['status']);
    }

    // -------------------------------------------------------------- vote

    public function testVoteRefusesGuestsBeforeTheLimiter(): void
    {
        $GLOBALS['__aiya_test_current_user_id'] = 0;

        $error = $this->call('vote', ['id' => 1, 'value' => [1]]);

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('aiya_not_logged_in', $error->get_error_code());
        self::assertSame(401, $error->get_error_data()['status']);
    }

    public function testVoteAnswersTheFreshTallyWithTheViewerState(): void
    {
        $response = $this->call('vote', ['id' => 1, 'value' => [2]]);

        self::assertInstanceOf(WP_REST_Response::class, $response);
        $data = $response->get_data()['data'];
        self::assertSame([2], $data['viewerOptions']);
        self::assertSame(1, $data['options'][1]['votes']);
        self::assertSame(1, $data['voterCount']);
    }

    public function testVoteDropsJunkEntriesFromTheBallotInsteadOfPassingThemOn(): void
    {
        $response = $this->call('vote', ['id' => 1, 'value' => ['x', 2, 0, -3]]);

        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame([2], $response->get_data()['data']['viewerOptions']);
    }

    public function testVoteRejectsAForeignOption(): void
    {
        $error = $this->call('vote', ['id' => 1, 'value' => [42]]);

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('aiya_invalid_param', $error->get_error_code());
        self::assertSame(400, $error->get_error_data()['status']);
    }
}

/**
 * The ArrayAccess request face the poll callbacks read (`$request['id']`,
 * `$request['value']`) — the CounterRequest precedent, local to this file.
 */
final class PollRequest extends FakeRestRequest implements \ArrayAccess
{
    /** @param array<string, mixed> $params */
    public function __construct(array $params = [])
    {
        parent::__construct(params: $params);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->get_params()[(string) $offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->get_param((string) $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
    }

    public function offsetUnset(mixed $offset): void
    {
    }
}
}
