<?php

namespace Modules\QuietAutoClosed\Services;

/**
 * Decides whether a pending FreeScout notification should be silenced.
 *
 * All of the framework-facing work - reading the conversation, registering
 * hooks - lives in the service provider. This class holds only the decision,
 * and reaches the database through an injected callable, so the rules below
 * can be exercised without booting Laravel or FreeScout.
 *
 * The rule, in one sentence: silence a "new conversation" alert when the
 * conversation is already closed *and* an automatic workflow is what closed
 * it.
 *
 * Core 1.8.236 added a second event type, EVENT_TYPE_USER_MOVED, which reuses
 * the same EVENT_NEW_CONVERSATION event list. It tells users that a ticket
 * has been moved into their mailbox. That alert is silenced only when, on top
 * of the rule above, the latest move was also made by the workflow user: a
 * workflow that moves and closes a ticket on arrival stays quiet, while a
 * person moving a workflow-closed ticket must still be announced.
 */
class SuppressionDecider
{
    /**
     * Reads persisted conversation state. Given a conversation id, returns an
     * array with two boolean keys:
     *
     *   closed             - the conversation is currently closed
     *   closed_by_workflow - the workflow pseudo-user is the one who closed it
     *
     * @var callable
     */
    private $readState;

    /**
     * The event id that means "a new conversation arrived" - FreeScout core's
     * \App\Subscription::EVENT_NEW_CONVERSATION. Injected rather than
     * hardcoded so this class never has to load a FreeScout class.
     *
     * @var int
     */
    private $newConversationEvent;

    /**
     * Reads who made the latest move of a conversation. Given a conversation
     * id, returns an array with one boolean key:
     *
     *   moved_by_workflow - the newest "moved from mailbox" record was made
     *                       by the workflow pseudo-user
     *
     * Null on cores that have no move event (1.8.232), in which case moves
     * are never suppressed.
     *
     * @var callable|null
     */
    private $readMover;

    /**
     * Decisions already made this pass, keyed by kind and conversation id
     * ("new:42", "moved:42").
     *
     * The answer cannot change within a single Subscription::processEvents()
     * pass - workflows have already run by then. The kind is part of the key
     * because an arrival and a move of the same conversation can occur in one
     * pass with different answers, so neither may reuse the other's verdict.
     * The provider flushes this at the end of each pass, so it never grows
     * past the conversations handled in one batch.
     *
     * @var array<string, bool>
     */
    private $memo = [];

    /**
     * Called with the \Throwable when a read fails and the decision fails
     * open. Optional; a failure of the callback itself is ignored.
     *
     * @var callable|null
     */
    private $onFailure;

    /**
     * @param callable      $readState
     * @param int           $newConversationEvent
     * @param callable|null $readMover
     * @param callable|null $onFailure
     */
    public function __construct(
        callable $readState,
        $newConversationEvent,
        ?callable $readMover = null,
        ?callable $onFailure = null
    ) {
        $this->onFailure = $onFailure;
        $this->readState = $readState;
        $this->newConversationEvent = (int) $newConversationEvent;
        $this->readMover = $readMover;
    }

    /**
     * Should the recipients for this notification be dropped?
     *
     * Deliberately conservative: anything unexpected - a missing
     * conversation, a malformed event list, a state reader that throws -
     * returns false and lets the notification through. Over-notifying is a
     * nuisance; under-notifying hides real tickets.
     *
     * @param mixed $events       Subscription event ids being notified about.
     * @param mixed $conversation The conversation, or null.
     *
     * @return bool
     */
    public function shouldSuppress($events, $conversation)
    {
        return $this->decide('new', $events, $conversation, function ($conversation_id) {
            return $this->isWorkflowClosed($conversation_id);
        });
    }

    /**
     * Should the recipients of a "ticket moved to your mailbox" alert be
     * dropped?
     *
     * Only when the conversation is workflow-closed *and* the latest move was
     * made by the workflow user. The mover is read only once the first
     * condition holds, so a move of an open or human-closed conversation
     * costs no more than the state read. A missing mover reader, a missing
     * move record or any failure all mean "notify".
     *
     * @param mixed $events
     * @param mixed $conversation
     *
     * @return bool
     */
    public function shouldSuppressMoved($events, $conversation)
    {
        if ($this->readMover === null) {
            return false;
        }

        return $this->decide('moved', $events, $conversation, function ($conversation_id) {
            return $this->isWorkflowClosed($conversation_id) && $this->isMovedByWorkflow($conversation_id);
        });
    }

    /**
     * Shared guard and memo for both decisions.
     *
     * Deliberately conservative, as above. A failed read records nothing: it
     * is retried on the next call and until then the notification goes out.
     *
     * @param string   $kind
     * @param mixed    $events
     * @param mixed    $conversation
     * @param callable $verdict
     *
     * @return bool
     */
    private function decide($kind, $events, $conversation, callable $verdict)
    {
        $conversation_id = $this->conversationId($conversation);

        // Both guards are checked before touching the database: an
        // unrecognisable conversation cannot be looked up, and the
        // overwhelming majority of notifications are replies, assignments and
        // notes, which must not pay for a lookup that could never affect
        // them.
        if ($conversation_id === null || !$this->isNewConversationEvent($events)) {
            return false;
        }

        $key = $kind . ':' . $conversation_id;

        if (!array_key_exists($key, $this->memo)) {
            try {
                $this->memo[$key] = (bool) $verdict($conversation_id);
            } catch (\Throwable $e) {
                $this->reportFailure($e);

                return false;
            }
        }

        return $this->memo[$key];
    }

    /**
     * @param \Throwable $e
     *
     * @return void
     */
    private function reportFailure(\Throwable $e)
    {
        if ($this->onFailure === null) {
            return;
        }

        try {
            call_user_func($this->onFailure, $e);
        } catch (\Throwable $ignored) {
            // Reporting must never be the thing that breaks notifications.
        }
    }

    /**
     * @param int $conversation_id
     *
     * @return bool
     */
    private function isWorkflowClosed($conversation_id)
    {
        $state = call_user_func($this->readState, $conversation_id);

        return is_array($state)
            && !empty($state['closed'])
            && !empty($state['closed_by_workflow']);
    }

    /**
     * @param int $conversation_id
     *
     * @return bool
     */
    private function isMovedByWorkflow($conversation_id)
    {
        $mover = call_user_func($this->readMover, $conversation_id);

        return is_array($mover) && !empty($mover['moved_by_workflow']);
    }

    /**
     * Forget memoized decisions. Called by the provider at the end of each
     * notification pass, and by tests.
     *
     * @return void
     */
    public function flush()
    {
        $this->memo = [];
    }

    /**
     * @param mixed $events
     *
     * @return bool
     */
    private function isNewConversationEvent($events)
    {
        if (!is_array($events)) {
            return false;
        }

        foreach ($events as $event) {
            // Core always supplies integer constants, but $events passes
            // through the public subscription.events_by_type filter, so
            // another module can reshape it. Anything that is not plainly a
            // number is not an event id: `true`, "1abc" and " 1" must not be
            // read as EVENT_NEW_CONVERSATION.
            if (!$this->isEventId($event)) {
                continue;
            }

            if ((int) $event === $this->newConversationEvent) {
                return true;
            }
        }

        return false;
    }

    /**
     * An event id is an integer, or a string of digits. Not a bool, not a
     * float, not a numeric-ish string.
     *
     * @param mixed $event
     *
     * @return bool
     */
    private function isEventId($event)
    {
        if (is_int($event)) {
            return true;
        }

        return is_string($event) && $event !== '' && ctype_digit($event);
    }

    /**
     * @param mixed $conversation
     *
     * @return int|null
     */
    private function conversationId($conversation)
    {
        if (!is_object($conversation)) {
            return null;
        }

        $id = isset($conversation->id) ? $conversation->id : null;

        // Integral only. Casting something like 7.9 would silently collide
        // with conversation 7 in the memo.
        if (!is_int($id) && !(is_string($id) && $id !== '' && ctype_digit($id))) {
            return null;
        }

        $id = (int) $id;

        return $id > 0 ? $id : null;
    }
}
