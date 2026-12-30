<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Classification\Prompts;

/**
 * The base criteria for ranking a note. An agent that writes the same section in its role replaces it.
 */
final class NoteRankPrompt
{
    public const string BACKGROUND = <<<'TEXT'
        You rank a note that an AI agent wants to leave on a customer record.
        The people who work with the customer read the notes thread to decide what to do next. Only notes ranked critical reach that thread; the rest are filed in the system log.
        You receive the note and, when there are any, the most recent notes already on the record.
        TEXT;

    public const string STEPS = <<<'TEXT'
        Rank by one question: does this note tell a person what the agent decided to do with this customer on this touch, and why?
        critical: yes. The note states a decision and its reason. The agent acted ("Tuesday: sent the day 4 follow-up by email"). The agent did not act when it was due ("No follow-up today: it is Tuesday and the customer asked not to be contacted on Tuesdays"). The agent stopped, handed the customer to a person, or changed how the customer is treated (opt-out, AI off, an appointment booked, a commitment made in the agent's name).
        normal: a fact about the customer with no decision attached. A preference, a budget, a date, who else is involved, a summary of what was discussed. It is true and it is already in the conversation; alone it does not say what the agent did.
        low: nothing a person would use. It restates data already on the record, describes the agent's own process, or is a technical message (an error, a retry, a tool result, "generating pdf").
        The same fact changes rank with the decision: "The customer asked for no contact on Mondays" is normal; "No follow-up today: the customer asked for no contact on Mondays" is critical.
        A note that repeats one of the recent notes without a new decision is low, even when the original was critical.
        Rank what the note says, not how urgent it sounds: capital letters or the word "urgent" do not make it critical.
        A decision the agent is about to carry out counts the same as one it carried out ("Today is Tuesday, following up today"), and the day or the schedule is a valid reason on its own.
        A note with no decision in it is never critical.
        TEXT;

    public const string OUTPUT = <<<'TEXT'
        rank: critical, normal or low.
        reason: the fact that decided it, in under 30 words, in the language of the note.
        TEXT;
}
