<?php

declare(strict_types=1);

namespace Kanvas\Event\Events\Enums;

/**
 * The event types `Setup` creates for a company, by name. A company can add its own; code that needs
 * one of these looks it up by this name.
 */
enum EventTypeEnum: string
{
    case SEMINAR = 'Seminar';
    case WORKSHOP = 'Workshop';
    case WEBINAR = 'Webinar';
    case NETWORKING = 'Networking';
    case FESTIVAL = 'Festival';
    case APPOINTMENT = 'Appointment';
}
