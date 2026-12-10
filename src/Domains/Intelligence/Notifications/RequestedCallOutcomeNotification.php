<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Notifications;

/**
 * "The call you asked for is done": how a requested call ended, sent to whoever asked for it, on the
 * person who was called. Delivered like the receptionist's messages (in-app and push); its own type
 * so it can be told apart and switched off on its own.
 */
class RequestedCallOutcomeNotification extends ReceptionistMessageNotification
{
}
