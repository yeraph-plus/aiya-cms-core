<?php

declare(strict_types=1);

namespace Aiya\Core\Tests\Unit;

use Aiya\Core\Api\Contract\PollResult;
use Aiya\Core\Domain\Poll\PollRenderScope;
use Aiya\Core\Domain\Poll\PollService;
use PHPUnit\Framework\TestCase;
use WP_Error;

require_once __DIR__ . '/../Fixture/RestDoubles.php';

/**
 * The poll domain over the fake wpdb: lazy instance creation keyed by the
 * owner+shape pair (in-place presentation edits, structural reshapes as
 * fresh instances), the ballot lifecycle (first vote, single-choice rule,
 * change-vote recount, withdraw, deadline refusal), the read projection
 * (distinct voters, viewer state, guest emptiness), and the two purge
 * companions (owner delete, account delete recount).
 */
final class PollServiceTest extends TestCase
{
    private PollService $service;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        // The identity projection: these tests read GMT in, GMT out — the
        // wire ISO shape is the injected presenter closure's business.
        $this->service = new PollService(static fn (string $gmt): string => $gmt);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        global $wpdb;

        return $wpdb->aiya_test_rows;
    }

    // ----------------------------------------------------------------- ensure

    public function testEnsureCreatesTheInstanceOnceAndReturnsTheSameId(): void
    {
        $first = $this->service->ensure('post', 5, 'Which one?', ['Alpha', 'Beta'], false, null);
        $second = $this->service->ensure('post', 5, 'Which one?', ['Alpha', 'Beta'], false, null);

        self::assertNotNull($first);
        self::assertSame($first, $second);
        self::assertCount(1, $this->rows()['wp_aiya_polls']);
        self::assertCount(2, $this->rows()['wp_aiya_poll_options']);
        $labels = array_map(static fn (array $row): string => (string) $row['label'], $this->rows()['wp_aiya_poll_options']);
        self::assertSame(['Alpha', 'Beta'], $labels, 'options land in stored order');
    }

    public function testEnsureKeepsTheInstanceAcrossPresentationEdits(): void
    {
        $id = $this->service->ensure('post', 5, 'Which one?', ['Alpha', 'Beta'], false, null);
        $edited = $this->service->ensure('post', 5, 'Which one exactly?', ['Alpha', 'Beta'], false, '2030-01-01 00:00:00');

        self::assertSame($id, $edited, 'a wording fix and a deadline change keep the ballots');
        $poll = $this->rows()['wp_aiya_polls'][0];
        self::assertSame('Which one exactly?', $poll['question']);
        self::assertSame('2030-01-01 00:00:00', $poll['ends_at']);
        self::assertCount(2, $this->rows()['wp_aiya_poll_options'], 'no duplicate option rows');
    }

    public function testEnsureStartsAFreshInstanceWhenTheOptionsChange(): void
    {
        $first = $this->service->ensure('post', 5, 'Q', ['Alpha', 'Beta'], false, null);
        $second = $this->service->ensure('post', 5, 'Q', ['Alpha', 'Beta', 'Gamma'], false, null);

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotSame($first, $second);
        self::assertCount(2, $this->rows()['wp_aiya_polls']);
    }

    public function testEnsureKeysOnTheOwnerSoTwoArticlesCarrySeparatePolls(): void
    {
        $a = $this->service->ensure('post', 5, 'Q', ['Alpha', 'Beta'], false, null);
        $b = $this->service->ensure('post', 9, 'Q', ['Alpha', 'Beta'], false, null);
        $c = $this->service->ensure('thread', 5, 'Q', ['Alpha', 'Beta'], false, null);

        self::assertSame([1, 2, 3], [$a, $b, $c]);
        self::assertCount(3, $this->rows()['wp_aiya_polls']);
    }

    public function testEnsureMemoizesPerRequest(): void
    {
        global $wpdb;
        $first = $this->service->ensure('post', 5, 'Q', ['Alpha', 'Beta'], false, null);
        $readsBefore = $wpdb->aiya_test_reads;
        $this->service->ensure('post', 5, 'Q', ['Alpha', 'Beta'], false, null);

        self::assertSame($readsBefore, $wpdb->aiya_test_reads, 'a repeat ensure within one request never re-probes');
    }

    public function testEnsureCapsTheOptionsAtTheServiceLimit(): void
    {
        $id = $this->service->ensure('post', 5, 'Q', array_map(
            static fn (int $i): string => 'Option ' . $i,
            range(1, 14)
        ), false, null);

        self::assertNotNull($id);
        self::assertCount(PollService::MAX_OPTIONS, $this->rows()['wp_aiya_poll_options']);
    }

    // ------------------------------------------------------------------- vote

    /** Seeds poll 1 with three options (ids 1-3) and returns the service. */
    private function seededPoll(bool $multiple = false, ?string $endsAt = null): PollService
    {
        global $wpdb;
        $wpdb->aiya_test_rows['wp_aiya_polls'] = [
            ['id' => 1, 'owner_type' => 'post', 'owner_id' => 5, 'attr_hash' => 'h', 'question' => 'Q', 'multiple' => $multiple ? 1 : 0, 'ends_at' => $endsAt, 'created_at' => '2026-01-01 00:00:00'],
        ];
        $wpdb->aiya_test_rows['wp_aiya_poll_options'] = [
            ['id' => 1, 'poll_id' => 1, 'label' => 'Alpha', 'sort' => 0, 'vote_count' => 0],
            ['id' => 2, 'poll_id' => 1, 'label' => 'Beta', 'sort' => 1, 'vote_count' => 0],
            ['id' => 3, 'poll_id' => 1, 'label' => 'Gamma', 'sort' => 2, 'vote_count' => 0],
        ];

        return $this->service;
    }

    public function testVoteStoresTheBallotStepsTheCountersAndProjectsTheViewerState(): void
    {
        $result = $this->seededPoll()->vote(1, 7, [2]);

        self::assertInstanceOf(PollResult::class, $result);
        self::assertSame(1, $result->options[1]['votes'], 'option ids 1-3 carry Alpha-Beta-Gamma');
        self::assertSame([2], $result->viewerOptions);
        self::assertSame(1, $result->voterCount);
        self::assertFalse($result->closed);
        self::assertSame('', $result->endsAt, 'an open-ended poll carries the empty wire stamp');
    }

    public function testVoteRefusesGuests(): void
    {
        $result = $this->seededPoll()->vote(1, 0, [1]);

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('aiya_not_logged_in', $result->get_error_code());
        self::assertSame(401, $result->get_error_data()['status']);
    }

    public function testVoteRejectsUnknownPollsAndForeignOptions(): void
    {
        $service = $this->seededPoll();

        $missing = $service->vote(99, 7, [1]);
        self::assertInstanceOf(WP_Error::class, $missing);
        self::assertSame('aiya_not_found', $missing->get_error_code());

        $foreign = $service->vote(1, 7, [42]);
        self::assertInstanceOf(WP_Error::class, $foreign);
        self::assertSame('aiya_invalid_param', $foreign->get_error_code());
    }

    public function testSingleChoiceDemandsExactlyOneOption(): void
    {
        $service = $this->seededPoll();

        $empty = $service->vote(1, 7, []);
        self::assertInstanceOf(WP_Error::class, $empty);

        $two = $service->vote(1, 7, [1, 2]);
        self::assertInstanceOf(WP_Error::class, $two);
        self::assertSame('aiya_invalid_param', $two->get_error_code());
        self::assertSame([], $this->rows()['wp_aiya_poll_votes'] ?? [], 'a refused ballot leaves no rows');
    }

    public function testMultiChoiceAcceptsSeveralOptionsAndDedupesTheBallot(): void
    {
        $result = $this->seededPoll(true)->vote(1, 7, [2, 2, 3]);

        self::assertInstanceOf(PollResult::class, $result);
        self::assertSame([2, 3], $result->viewerOptions);
        $counts = array_map(static fn (array $option): int => $option['votes'], $result->options);
        self::assertSame([0, 1, 1], $counts);
    }

    public function testChangeVoteMovesTheCountsAndTheViewerState(): void
    {
        $service = $this->seededPoll();
        $service->vote(1, 7, [1]);
        $second = $service->vote(1, 7, [1, 3]);
        $third = $service->vote(1, 7, [2]);

        self::assertSame([2], $third->viewerOptions);
        self::assertSame([0, 1, 0], array_map(static fn (array $option): int => $option['votes'], $third->options));
        self::assertSame(1, $third->voterCount, 'a changed ballot is still one voter');
        self::assertCount(1, $this->rows()['wp_aiya_poll_votes'], 'no stale ballot rows survive a change');
        self::assertSame(7, (int) $this->rows()['wp_aiya_poll_votes'][0]['user_id']);
    }

    public function testMultiWithdrawLeavesNoBallotAndZeroCounts(): void
    {
        $service = $this->seededPoll(true);
        $service->vote(1, 7, [1, 2]);
        $withdrawn = $service->vote(1, 7, []);

        self::assertInstanceOf(PollResult::class, $withdrawn);
        self::assertSame([], $withdrawn->viewerOptions);
        self::assertSame(0, $withdrawn->voterCount);
        self::assertSame([0, 0, 0], array_map(static fn (array $option): int => $option['votes'], $withdrawn->options));
    }

    public function testAChangeVoteSurvivesACounterAlreadyAtZero(): void
    {
        global $wpdb;
        $service = $this->seededPoll();

        // The concurrent same-user vote race's residue: this viewer's ballot
        // row survives, but the paired counter step already landed on the
        // other transaction (the option count sits at 0). The down-step is
        // a matched-but-unchanged no-op, not a database failure (0.139.1).
        $wpdb->aiya_test_rows['wp_aiya_poll_votes'] = [
            ['id' => 1, 'poll_id' => 1, 'option_id' => 1, 'user_id' => 7, 'created_at' => '2026-01-02 00:00:00'],
        ];

        $result = $service->vote(1, 7, [2]);

        self::assertInstanceOf(PollResult::class, $result);
        self::assertSame([2], $result->viewerOptions);
        self::assertSame([0, 1, 0], array_map(static fn (array $option): int => $option['votes'], $result->options));
        self::assertCount(1, $this->rows()['wp_aiya_poll_votes'], 'the replaced ballot is the only survivor');
    }

    public function testClosedPollRefusesBallotsButStillReads(): void
    {
        $service = $this->seededPoll(false, '2000-01-01 00:00:00');

        $vote = $service->vote(1, 7, [1]);
        self::assertInstanceOf(WP_Error::class, $vote);
        self::assertSame('aiya_poll_closed', $vote->get_error_code());
        self::assertSame(409, $vote->get_error_data()['status']);

        $result = $service->results(1, 7);
        self::assertInstanceOf(PollResult::class, $result);
        self::assertTrue($result->closed);
        self::assertSame([], $result->viewerOptions, 'a closed poll shows no viewer ballot to re-cast');
    }

    // ---------------------------------------------------------------- results

    public function testResultsOrderTheOptionsByStoredSortAndReadEmptyForGuests(): void
    {
        global $wpdb;
        $wpdb->aiya_test_rows['wp_aiya_polls'] = [
            ['id' => 1, 'owner_type' => 'post', 'owner_id' => 5, 'attr_hash' => 'h', 'question' => 'Q', 'multiple' => 1, 'ends_at' => null, 'created_at' => '2026-01-01 00:00:00'],
        ];
        // Deliberately out of sort order: the projection re-sorts.
        $wpdb->aiya_test_rows['wp_aiya_poll_options'] = [
            ['id' => 2, 'poll_id' => 1, 'label' => 'Beta', 'sort' => 1, 'vote_count' => 3],
            ['id' => 1, 'poll_id' => 1, 'label' => 'Alpha', 'sort' => 0, 'vote_count' => 1],
        ];
        $wpdb->aiya_test_rows['wp_aiya_poll_votes'] = [
            ['id' => 1, 'poll_id' => 1, 'option_id' => 2, 'user_id' => 7, 'created_at' => '2026-01-02 00:00:00'],
            ['id' => 2, 'poll_id' => 1, 'option_id' => 1, 'user_id' => 8, 'created_at' => '2026-01-02 00:00:00'],
            ['id' => 3, 'poll_id' => 1, 'option_id' => 2, 'user_id' => 8, 'created_at' => '2026-01-02 00:00:00'],
        ];

        $guest = $this->service->results(1, 0);
        self::assertInstanceOf(PollResult::class, $guest);
        self::assertSame(2, $guest->voterCount, 'two voters, three ballots');
        self::assertSame([], $guest->viewerOptions);
        self::assertSame(['Alpha', 'Beta'], array_map(static fn (array $option): string => $option['label'], $guest->options));

        $viewer = $this->service->results(1, 8);
        self::assertInstanceOf(PollResult::class, $viewer);
        self::assertSame([1, 2], $viewer->viewerOptions);
    }

    public function testResultsAnswerNullForAMissingPoll(): void
    {
        self::assertNull($this->service->results(99, 7));
    }

    // ------------------------------------------------------------------ purge

    public function testPurgeForOwnerDropsTheInstancesAndTheirRows(): void
    {
        global $wpdb;
        $this->service->ensure('post', 5, 'Q', ['Alpha', 'Beta'], false, null);
        $this->service->ensure('post', 9, 'Q', ['Alpha', 'Beta'], false, null);
        $wpdb->aiya_test_rows['wp_aiya_poll_votes'] = [
            ['id' => 1, 'poll_id' => 1, 'option_id' => 1, 'user_id' => 7, 'created_at' => '2026-01-02 00:00:00'],
        ];

        self::assertTrue($this->service->purgeForOwner('post', 5));

        $pollIds = array_map(static fn (array $row): int => (int) $row['id'], $this->rows()['wp_aiya_polls']);
        self::assertSame([2], $pollIds, 'only the other owner\'s instance survives');
        self::assertCount(0, $this->rows()['wp_aiya_poll_votes'], 'the first instance\'s ballots died with it');
    }

    public function testDeleteAccountDataRemovesTheBallotsAndRecounts(): void
    {
        global $wpdb;
        $this->seededPoll(true);
        $this->service->vote(1, 7, [1, 2]);
        $this->service->vote(1, 8, [2]);

        self::assertTrue($this->service->deleteAccountData(7));

        self::assertCount(1, $this->rows()['wp_aiya_poll_votes'], 'only the other voter\'s ballot survives');
        $counts = array_map(static fn (array $row): int => (int) $row['vote_count'], $this->rows()['wp_aiya_poll_options']);
        self::assertSame([0, 1, 0], $counts, 'the recount folds to the surviving ballots');
    }
}
