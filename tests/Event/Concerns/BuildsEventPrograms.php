<?php

declare(strict_types=1);

namespace Tests\Event\Concerns;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventVersion;
use Kanvas\Event\Events\Models\EventVersionParticipant;
use Kanvas\Event\Participants\Models\Participant;
use Kanvas\Event\Participants\Models\ParticipantType;
use Kanvas\Event\Programs\Actions\CreateProgramAction;
use Kanvas\Event\Programs\DataTransferObject\Program as ProgramData;
use Kanvas\Event\Programs\Models\Program;
use Kanvas\Event\Programs\Models\ProgramProgress;
use Kanvas\Event\Themes\Models\ThemeArea;
use Kanvas\Guild\Customers\Models\People;

/**
 * Needs `$apps`, `$user` and `$company` on the test, and the Event `Setup` already run.
 */
trait BuildsEventPrograms
{
    use CreatesEventVersions;

    /**
     * @param array<int, Event> $events
     */
    private function createProgram(array $events, ?int $requiredCount = null): Program
    {
        return new CreateProgramAction(
            ProgramData::from($this->apps, $this->user, $this->company, [
                'name' => 'Leadership track ' . uniqid(),
                'event_ids' => array_map(fn (Event $event): int => $event->getId(), $events),
                'required_count' => $requiredCount,
            ]),
        )->execute();
    }

    private function versionEndingOn(Event $event, Carbon $endsOn): EventVersion
    {
        return $this->createEventVersion($event, startAt: $endsOn->copy()->subDay());
    }

    private function createPerson(): People
    {
        $person = new People();
        $person->apps_id = $this->apps->getId();
        $person->companies_id = $this->company->getId();
        $person->users_id = $this->user->getId();
        $person->firstname = 'Program';
        $person->lastname = 'Learner ' . uniqid();
        $person->name = $person->firstname . ' ' . $person->lastname;
        $person->generateUuidIfMissing()->saveQuietly();

        return $person;
    }

    /**
     * A new participant row every time: one person holding several is what a merge leaves behind.
     */
    private function createParticipant(People $person): Participant
    {
        $participant = new Participant();
        $participant->forceFill([
            'uuid' => Str::uuid()->toString(),
            'apps_id' => $this->apps->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->user->getId(),
            'people_id' => $person->getId(),
            'theme_area_id' => $this->firstId(ThemeArea::class),
            'slug' => 'program-learner-' . Str::uuid()->toString(),
        ]);
        $participant->saveQuietly();

        return $participant;
    }

    /**
     * Saved quietly: the registration's own observer fires workflows these tests are not about.
     * A test that is about the trigger saves through `registerLoudly()`.
     */
    private function register(
        People $person,
        EventVersion $version,
        ?ParticipantType $type = null,
        ?Participant $participant = null
    ): EventVersionParticipant {
        $participant ??= $this->createParticipant($person);
        $registration = $this->newRegistration($participant, $version, $type);
        $registration->saveQuietly();

        return $registration;
    }

    private function newRegistration(
        Participant $participant,
        EventVersion $version,
        ?ParticipantType $type = null
    ): EventVersionParticipant {
        $registration = new EventVersionParticipant();
        $registration->forceFill([
            'event_version_id' => $version->getId(),
            'participant_id' => $participant->getId(),
            'participant_type_id' => $type?->getId() ?? $this->firstId(ParticipantType::class),
            'ticket_price' => 0,
            'discount' => 0,
            'is_deleted' => false,
        ]);

        return $registration;
    }

    private function createParticipantType(bool $countsAsAttendance): ParticipantType
    {
        return ParticipantType::create([
            'apps_id' => $this->apps->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->user->getId(),
            'name' => 'Type ' . uniqid(),
            'counts_as_attendance' => $countsAsAttendance,
        ]);
    }

    private function progressOf(Program $program, People $person): ?ProgramProgress
    {
        return ProgramProgress::query()
            ->where('program_id', $program->getId())
            ->where('people_id', $person->getId())
            ->first();
    }
}
