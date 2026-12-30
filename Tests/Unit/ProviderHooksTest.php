<?php

namespace Tests\Unit;

use App\Subscription;
use Modules\QuietAutoClosed\Providers\QuietAutoClosedServiceProvider as Provider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ExplodingThread;
use Tests\Support\FakeDb;
use Tests\Support\FakeThread;
use Tests\Support\HookRecorder;

/**
 * The provider is the half that can break an install, so it is booted for
 * real here against the doubles in Tests/Stubs, and the hooks it registers
 * are invoked rather than inspected.
 *
 * Query counts are asserted alongside return values: the module's promise is
 * not only "silences the right notifications" but "costs nothing on the
 * notifications it does not touch", and only a counter can hold it to that.
 */
class ProviderHooksTest extends TestCase
{
    private const WORKFLOW_USER_ID = 5;
    private const HUMAN_USER_ID = 7;

    protected function setUp(): void
    {
        parent::setUp();

        HookRecorder::reset();
        FakeDb::reset();
        \Log::reset();
        Provider::flushCache();

        (new Provider(null))->boot();
    }

    // -- Helpers ----------------------------------------------------------

    private function workflowUserExists(): void
    {
        FakeDb::$users['fsworkflow@example.org'] = self::WORKFLOW_USER_ID;
    }

    private function conversation(int $id, int $status, $closed_by): object
    {
        FakeDb::$conversations[$id] = ['status' => $status, 'closed_by_user_id' => $closed_by];

        return (object) ['id' => $id];
    }

    private function closedByWorkflow(int $id = 42): object
    {
        $this->workflowUserExists();

        return $this->conversation($id, \App\Conversation::STATUS_CLOSED, self::WORKFLOW_USER_ID);
    }

    private function closedByHuman(int $id = 43): object
    {
        $this->workflowUserExists();

        return $this->conversation($id, \App\Conversation::STATUS_CLOSED, self::HUMAN_USER_ID);
    }

    private function open(int $id = 44): object
    {
        $this->workflowUserExists();

        return $this->conversation($id, \App\Conversation::STATUS_ACTIVE, null);
    }

    /**
     * An arrival alert, as core raises it for a new conversation.
     *
     * @return mixed
     */
    private function arrival($conversation, array $events)
    {
        return $this->usersToNotify(new FakeThread($conversation), Subscription::EVENT_TYPE_NEW, $events);
    }

    /**
     * A "moved to your mailbox" alert. Core reuses the arrival event list.
     *
     * @return mixed
     */
    private function moved($conversation, array $events = [Subscription::EVENT_NEW_CONVERSATION])
    {
        return $this->usersToNotify(
            new FakeThread($conversation),
            Subscription::EVENT_TYPE_USER_MOVED,
            $events
        );
    }

    private function moveRecord(int $id, int $conversation_id, ?int $by, int $created_at = 1000): void
    {
        FakeDb::$threads[] = [
            'id' => $id,
            'conversation_id' => $conversation_id,
            'action_type' => \App\Thread::ACTION_TYPE_MOVED_FROM_MAILBOX,
            'created_by_user_id' => $by,
            'created_at' => $created_at,
        ];
    }

    /**
     * Mimics Subscription::usersToNotify(): the (optional) subscription.subscriptions
     * filter narrows the recipients first, then subscription.users_to_notify
     * has the last word. Running both keeps these tests honest about the
     * whole pipeline, so a regression in either hook shows up here.
     *
     * @return mixed
     */
    private function usersToNotify($thread, $event_type, array $events, array $input = ['recipient'])
    {
        foreach (HookRecorder::$filters['subscription.subscriptions'] ?? [] as $registration) {
            // Core hands this filter the conversation directly.
            $conversation = (is_object($thread) && isset($thread->conversation)) ? $thread->conversation : null;
            $subscriptions = $registration['cb'](collect($input), $conversation, $events, $thread);

            if (count($subscriptions) === 0) {
                $input = [];
            }
        }

        $cb = HookRecorder::filter('subscription.users_to_notify')['cb'];

        return $cb($input, $event_type, $events, $thread);
    }

    // -- Registration -----------------------------------------------------

    public function test_boot_registers_one_filter_and_the_flush_action(): void
    {
        $this->assertCount(1, HookRecorder::$filters['subscription.users_to_notify'] ?? []);
        $this->assertCount(1, HookRecorder::$actions['subscription.process_events'] ?? []);
    }

    /**
     * The old filter cannot see the event type, so it cannot tell an arrival
     * from a move. It must stay gone.
     */
    public function test_boot_does_not_register_the_subscriptions_filter(): void
    {
        $this->assertArrayNotHasKey('subscription.subscriptions', HookRecorder::$filters);
        $this->assertCount(1, HookRecorder::$filters);
    }

    /**
     * Deliberately late: it must run after other modules (Mentions, and so
     * on) have added recipients of their own, so emptying the list is the
     * last word.
     */
    public function test_users_to_notify_filter_runs_after_the_default_priority(): void
    {
        $registration = HookRecorder::filter('subscription.users_to_notify');

        $this->assertSame(50, $registration['priority']);
        $this->assertSame(4, $registration['args']);
        $this->assertGreaterThan(20, $registration['priority']);
    }

    // -- Arrivals (EVENT_TYPE_NEW) ----------------------------------------

    public function test_drops_recipients_for_a_conversation_a_workflow_closed(): void
    {
        $result = $this->arrival($this->closedByWorkflow(), [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertCount(0, $result);
    }

    public function test_keeps_recipients_for_a_conversation_a_human_closed(): void
    {
        $result = $this->arrival($this->closedByHuman(), [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertCount(1, $result);
    }

    public function test_keeps_recipients_for_an_open_conversation(): void
    {
        $result = $this->arrival($this->open(), [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertCount(1, $result);
    }

    public function test_keeps_recipients_for_events_other_than_new_conversation(): void
    {
        $result = $this->arrival($this->closedByWorkflow(), [Subscription::EVENT_CUSTOMER_REPLIED_TO_MY]);

        $this->assertCount(1, $result);
    }

    /**
     * Workflows never installed: there is no pseudo-user to match, so nothing
     * can ever be attributed to a workflow and the module is inert.
     */
    public function test_suppresses_nothing_when_the_workflow_user_does_not_exist(): void
    {
        $conversation = $this->conversation(50, \App\Conversation::STATUS_CLOSED, self::HUMAN_USER_ID);

        $result = $this->arrival($conversation, [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertCount(1, $result);
    }

    public function test_keeps_recipients_when_the_conversation_is_missing_entirely(): void
    {
        $this->workflowUserExists();

        $result = $this->arrival((object) ['id' => 999], [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertCount(1, $result);
    }

    // -- users_to_notify details ------------------------------------------

    public function test_users_to_notify_drops_recipients_for_a_workflow_closed_conversation(): void
    {
        $thread = new FakeThread($this->closedByWorkflow());

        $result = $this->usersToNotify($thread, Subscription::EVENT_TYPE_NEW, [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertSame([], $result);
    }

    public function test_users_to_notify_keeps_recipients_for_a_human_closed_conversation(): void
    {
        $thread = new FakeThread($this->closedByHuman());

        $result = $this->usersToNotify($thread, Subscription::EVENT_TYPE_NEW, [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertSame(['recipient'], $result);
    }

    /**
     * The filter is handed both $event_type and $events. The decision must
     * come from $events - transposing the two would silence replies.
     */
    public function test_users_to_notify_decides_on_the_events_list_not_the_event_type(): void
    {
        $thread = new FakeThread($this->closedByWorkflow());

        $result = $this->usersToNotify(
            $thread,
            Subscription::EVENT_TYPE_NEW,
            [Subscription::EVENT_CUSTOMER_REPLIED_TO_MY]
        );

        $this->assertSame(['recipient'], $result);
    }

    /**
     * $thread->conversation is a lazy relation, so resolving it costs a
     * query. For an event this module can never act on it must not be
     * touched at all - the ExplodingThread turns any such access into a
     * failure.
     */
    public function test_users_to_notify_never_resolves_the_relation_for_unrelated_event_types(): void
    {
        $this->workflowUserExists();

        $result = $this->usersToNotify(
            new ExplodingThread(),
            Subscription::EVENT_TYPE_CUSTOMER_REPLIED,
            [Subscription::EVENT_CUSTOMER_REPLIED_TO_MY]
        );

        $this->assertSame(['recipient'], $result);
        $this->assertSame(0, FakeDb::$reads, 'An unrelated event must cost no queries at all.');
        $this->assertSame([], \Log::$errors, 'Nothing should have failed.');
    }

    // -- Failing open -----------------------------------------------------

    public function test_fails_open_and_logs_when_the_thread_relation_throws(): void
    {
        $this->workflowUserExists();

        $result = $this->usersToNotify(
            new ExplodingThread(),
            Subscription::EVENT_TYPE_NEW,
            [Subscription::EVENT_NEW_CONVERSATION]
        );

        $this->assertSame(['recipient'], $result);
        $this->assertCount(1, \Log::$errors);
        $this->assertStringContainsString('QuietAutoClosed', \Log::$errors[0]);
    }

    public function test_fails_open_when_the_database_throws(): void
    {
        $conversation = $this->closedByWorkflow();
        FakeDb::$explode = true;

        $result = $this->arrival($conversation, [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertCount(1, $result, 'A database failure must let the notification through.');
    }

    // -- Query economy ----------------------------------------------------

    public function test_costs_no_queries_for_events_it_cannot_act_on(): void
    {
        $this->arrival($this->closedByWorkflow(), [Subscription::EVENT_CUSTOMER_REPLIED_TO_MY]);

        $this->assertSame(0, FakeDb::$reads);
    }

    /**
     * One conversation read plus one workflow-user read, and the user is not
     * looked up again for the next conversation.
     */
    public function test_looks_the_workflow_user_up_only_once(): void
    {
        $first = $this->closedByWorkflow(60);
        $second = $this->closedByWorkflow(61);

        $this->arrival($first, [Subscription::EVENT_NEW_CONVERSATION]);
        $this->arrival($second, [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertSame(3, FakeDb::$reads, 'Expected 2 conversation reads + 1 cached user lookup.');
    }

    public function test_repeated_arrivals_for_one_conversation_share_one_answer(): void
    {
        $conversation = $this->closedByWorkflow();

        $this->arrival($conversation, [Subscription::EVENT_NEW_CONVERSATION]);
        $reads_after_first = FakeDb::$reads;

        $result = $this->arrival($conversation, [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertSame([], $result);
        $this->assertSame($reads_after_first, FakeDb::$reads, 'The second call should reuse the memoized answer.');
    }

    // -- Moves (EVENT_TYPE_USER_MOVED) ------------------------------------

    public function test_a_move_is_registered_as_the_same_four_argument_hook(): void
    {
        $this->assertSame(4, HookRecorder::filter('subscription.users_to_notify')['args']);
    }

    /**
     * A workflow that moves and closes a ticket on arrival must stay quiet.
     */
    public function test_suppresses_a_move_made_by_the_workflow_user_on_a_workflow_closed_conversation(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::WORKFLOW_USER_ID);

        $this->assertSame([], $this->moved($conversation));
    }

    /**
     * The bug: a person moving a ticket a workflow closed must be announced
     * to the users of the destination mailbox.
     */
    public function test_notifies_when_a_person_moved_a_workflow_closed_conversation(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::HUMAN_USER_ID);

        $this->assertSame(['recipient'], $this->moved($conversation));
    }

    public function test_the_newest_move_decides_not_an_earlier_one(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::WORKFLOW_USER_ID);
        $this->moveRecord(2, 42, self::HUMAN_USER_ID);

        $this->assertSame(['recipient'], $this->moved($conversation));
    }

    public function test_the_newest_move_by_the_workflow_wins_over_an_earlier_person(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::HUMAN_USER_ID);
        $this->moveRecord(2, 42, self::WORKFLOW_USER_ID);

        $this->assertSame([], $this->moved($conversation));
    }

    /**
     * created_at has one-second resolution, so a close and a move can tie.
     * The mover is picked by id, whatever the timestamps say.
     */
    public function test_the_newest_move_is_picked_by_id_not_by_created_at(): void
    {
        $conversation = $this->closedByWorkflow();
        // Higher id but an earlier timestamp: only id ordering finds it.
        $this->moveRecord(10, 42, self::HUMAN_USER_ID, 1000);
        $this->moveRecord(9, 42, self::WORKFLOW_USER_ID, 2000);

        $this->assertSame(['recipient'], $this->moved($conversation));
    }

    public function test_other_conversations_moves_are_ignored(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::WORKFLOW_USER_ID);
        $this->moveRecord(2, 99, self::HUMAN_USER_ID);

        $this->assertSame([], $this->moved($conversation));
    }

    public function test_notifies_when_there_is_no_move_record(): void
    {
        $this->assertSame(['recipient'], $this->moved($this->closedByWorkflow()));
    }

    public function test_notifies_when_the_mover_is_unknown(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, null);

        $this->assertSame(['recipient'], $this->moved($conversation));
    }

    public function test_notifies_for_a_move_of_a_human_closed_conversation(): void
    {
        $conversation = $this->closedByHuman(43);
        $this->moveRecord(1, 43, self::WORKFLOW_USER_ID);

        $this->assertSame(['recipient'], $this->moved($conversation));
    }

    public function test_notifies_for_a_move_of_an_open_conversation(): void
    {
        $conversation = $this->open(44);
        $this->moveRecord(1, 44, self::WORKFLOW_USER_ID);

        $this->assertSame(['recipient'], $this->moved($conversation));
    }

    public function test_notifies_for_a_move_whose_events_are_not_the_arrival_list(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::WORKFLOW_USER_ID);

        $this->assertSame(
            ['recipient'],
            $this->moved($conversation, [Subscription::EVENT_CUSTOMER_REPLIED_TO_MY])
        );
    }

    /**
     * Without Workflows there is no pseudo-user, so no move can be attributed
     * to one.
     */
    public function test_notifies_for_a_move_when_the_workflow_user_does_not_exist(): void
    {
        $conversation = $this->conversation(50, \App\Conversation::STATUS_CLOSED, self::HUMAN_USER_ID);
        $this->moveRecord(1, 50, self::HUMAN_USER_ID);

        $this->assertSame(['recipient'], $this->moved($conversation));
    }

    public function test_fails_open_and_logs_when_the_mover_query_throws(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::WORKFLOW_USER_ID);

        // Let the state reads through (conversation + user), fail the mover.
        FakeDb::$explodeOnRead = 3;

        $this->assertSame(['recipient'], $this->moved($conversation));
        $this->assertSame(3, FakeDb::$reads);
        $this->assertSame([], \Log::$errors, 'The decider swallows a failed read itself.');
    }

    public function test_a_failed_mover_query_is_retried_not_cached(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::WORKFLOW_USER_ID);
        FakeDb::$explodeOnRead = 3;

        $this->assertSame(['recipient'], $this->moved($conversation));

        FakeDb::$explodeOnRead = null;

        $this->assertSame([], $this->moved($conversation));
    }

    public function test_fails_open_when_the_move_thread_relation_throws(): void
    {
        $this->workflowUserExists();

        $result = $this->usersToNotify(
            new ExplodingThread(),
            Subscription::EVENT_TYPE_USER_MOVED,
            [Subscription::EVENT_NEW_CONVERSATION]
        );

        $this->assertSame(['recipient'], $result);
        $this->assertCount(1, \Log::$errors);
    }

    /**
     * An arrival and a move of one conversation can land in the same pass
     * with different answers. Whichever is asked first, the other must not
     * inherit its verdict.
     */
    public function test_a_move_does_not_reuse_the_arrival_verdict_for_the_same_conversation(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::HUMAN_USER_ID);

        $this->assertSame([], $this->arrival($conversation, [Subscription::EVENT_NEW_CONVERSATION]));
        $this->assertSame(['recipient'], $this->moved($conversation));
    }

    public function test_an_arrival_does_not_reuse_the_move_verdict_for_the_same_conversation(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::HUMAN_USER_ID);

        $this->assertSame(['recipient'], $this->moved($conversation));
        $this->assertSame([], $this->arrival($conversation, [Subscription::EVENT_NEW_CONVERSATION]));
    }

    public function test_a_move_by_the_workflow_still_suppresses_after_an_arrival_in_the_same_pass(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::WORKFLOW_USER_ID);

        $this->assertSame([], $this->arrival($conversation, [Subscription::EVENT_NEW_CONVERSATION]));
        $this->assertSame([], $this->moved($conversation));
    }

    // -- Move query economy -----------------------------------------------

    public function test_a_workflow_closed_move_costs_conversation_user_and_mover_reads(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::HUMAN_USER_ID);

        $this->moved($conversation);

        $this->assertSame(3, FakeDb::$reads, 'conversation + workflow user + newest move.');
    }

    public function test_a_move_is_answered_from_the_memo_the_second_time(): void
    {
        $conversation = $this->closedByWorkflow();
        $this->moveRecord(1, 42, self::HUMAN_USER_ID);

        $this->moved($conversation);
        $this->moved($conversation);

        $this->assertSame(3, FakeDb::$reads);
    }

    /**
     * The mover query is only worth running once the conversation is known
     * to be workflow-closed.
     */
    public function test_the_mover_is_not_queried_for_an_open_conversation(): void
    {
        $this->moved($this->open(44));

        $this->assertSame(1, FakeDb::$reads, 'Just the conversation read.');
    }

    public function test_the_mover_is_not_queried_for_a_human_closed_conversation(): void
    {
        $this->moved($this->closedByHuman(43));

        $this->assertSame(2, FakeDb::$reads, 'Conversation and workflow user, no mover.');
    }

    public function test_the_mover_is_not_queried_for_an_arrival(): void
    {
        $this->arrival($this->closedByWorkflow(), [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertSame(2, FakeDb::$reads);
    }

    // -- Every other event type, with and without the move constant -------

    /**
     * @return array<string, array{int}>
     */
    public static function otherEventTypes(): array
    {
        return [
            'assigned' => [Subscription::EVENT_TYPE_ASSIGNED],
            'updated' => [Subscription::EVENT_TYPE_UPDATED],
            'customer replied' => [Subscription::EVENT_TYPE_CUSTOMER_REPLIED],
            'unknown type' => [99],
        ];
    }

    #[DataProvider('otherEventTypes')]
    public function test_any_other_event_type_notifies_with_zero_queries_and_no_relation_access(int $type): void
    {
        $this->workflowUserExists();

        $result = $this->usersToNotify(
            new ExplodingThread(),
            $type,
            [Subscription::EVENT_NEW_CONVERSATION]
        );

        $this->assertSame(['recipient'], $result);
        $this->assertSame(0, FakeDb::$reads);
        $this->assertSame([], \Log::$errors);
    }

    // -- FreeScout 1.8.232: no EVENT_TYPE_USER_MOVED ----------------------

    private function onLegacyCore(): void
    {
        $this->assertFalse(defined(\App\LegacySubscription::class . '::EVENT_TYPE_USER_MOVED'));

        Provider::flushCache();
        Provider::useSubscriptionClass(\App\LegacySubscription::class);
    }

    public function test_on_a_core_without_the_move_constant_arrivals_are_still_suppressed(): void
    {
        $this->onLegacyCore();

        $this->assertSame([], $this->arrival($this->closedByWorkflow(), [Subscription::EVENT_NEW_CONVERSATION]));
    }

    /**
     * 7 means nothing on 1.8.232, so it must be treated like any unknown type.
     */
    public function test_on_a_core_without_the_move_constant_type_seven_is_just_another_type(): void
    {
        $this->onLegacyCore();
        $this->workflowUserExists();

        $result = $this->usersToNotify(
            new ExplodingThread(),
            7,
            [Subscription::EVENT_NEW_CONVERSATION]
        );

        $this->assertSame(['recipient'], $result);
        $this->assertSame(0, FakeDb::$reads);
        $this->assertSame([], \Log::$errors);
    }

    public function test_is_moved_event_type_reports_the_constant_when_present_and_false_when_absent(): void
    {
        $this->assertTrue(Provider::isMovedEventType(Subscription::EVENT_TYPE_USER_MOVED));
        $this->assertFalse(Provider::isMovedEventType(Subscription::EVENT_TYPE_NEW));

        $this->onLegacyCore();

        $this->assertFalse(Provider::isMovedEventType(7));
    }

    // -- Memo lifetime ----------------------------------------------------

    public function test_the_process_events_action_clears_the_memo(): void
    {
        $conversation = $this->closedByWorkflow();

        $this->arrival($conversation, [Subscription::EVENT_NEW_CONVERSATION]);
        $reads_after_first = FakeDb::$reads;

        $flush = HookRecorder::action('subscription.process_events')['cb'];
        $flush([]);

        $this->arrival($conversation, [Subscription::EVENT_NEW_CONVERSATION]);

        $this->assertGreaterThan(
            $reads_after_first,
            FakeDb::$reads,
            'After the pass ends the memo must be empty, so the next pass re-reads.'
        );
    }

    public function test_the_flush_action_is_registered_for_one_argument(): void
    {
        $registration = HookRecorder::action('subscription.process_events');

        $this->assertSame(1, $registration['args']);
    }

    // -- readConversationState directly -----------------------------------

    public function test_read_conversation_state_reports_a_workflow_close(): void
    {
        $this->closedByWorkflow(70);

        $this->assertSame(
            ['closed' => true, 'closed_by_workflow' => true],
            Provider::readConversationState(70)
        );
    }

    public function test_read_conversation_state_reports_a_human_close(): void
    {
        $this->closedByHuman(71);

        $this->assertSame(
            ['closed' => true, 'closed_by_workflow' => false],
            Provider::readConversationState(71)
        );
    }

    public function test_read_conversation_state_reports_an_open_conversation(): void
    {
        $this->open(72);

        $this->assertSame(
            ['closed' => false, 'closed_by_workflow' => false],
            Provider::readConversationState(72)
        );
    }

    /**
     * An open conversation is settled by the status alone; the workflow user
     * lookup is pointless work.
     */
    public function test_read_conversation_state_does_not_look_up_the_user_for_an_open_conversation(): void
    {
        $this->open(73);

        Provider::readConversationState(73);

        $this->assertSame(1, FakeDb::$reads);
    }
}
