<?php

declare(strict_types=1);

namespace Kanvas\Workflow\Enums;

use InvalidArgumentException;

enum WorkflowEnum: string
{
    case CREATED = 'created';
    case UPDATED = 'updated';
    case DELETED = 'deleted';
    case CREATING = 'creating';
    case UPDATING = 'updating';
    case REGISTERED = 'registered';
    case ATTACH_FILE = 'attach-file';
    case USER_LOGIN = 'user-login';
    case USER_LOGOUT = 'user-logout';
    case AFTER_FORGOT_PASSWORD = 'after-forgot-password';
    case PUSH = 'push';
    case PULL = 'pull';
    case FETCH = 'fetch';
    case REQUEST_FORGOT_PASSWORD = 'request-forgot-password';
    case CREATE_CUSTOM_FIELD = 'create-custom-field';
    case CREATE_CUSTOM_FIELDS = 'create-custom-fields';
    case SEARCH = 'search';
    case AFTER_PRODUCT_IMPORT = 'after-product-import';
    case SYNC_SHOPIFY = 'sync-shopify';
    case AFTER_CREATE_ORDER = 'after-create-order';
    case GENERATE = 'generate';
    case AFTER_RUNNING_RECEIVER = 'after-running-receiver';
    case AFTER_MESSAGE_INTERACTION = 'after-message-interaction';
    case AFTER_PAYMENT_INTENT = 'after-payment-intent';
    case AFTER_PAYMENT_AUTHORIZED = 'after-payment-authorized';
    case AFTER_REFUND = 'after-refund';
    /**
     * @deprecated Carries no target engagement, so its report lands in a second folder. Use
     *             GENERATE_ID_VERIFICATION; drop this case and its `rules_types` row once the Phalcon
     *             controller and the frontend have both migrated.
     */
    case AFTER_ID_VERIFICATION = 'after-id-verification';
    case GENERATE_ID_VERIFICATION = 'generate-id-verification';
    case DURING_WORKFLOW = 'during-workflow';
    case AFTER_ADDING_MESSAGE_TO_CHANNEL = 'after-adding-message-to-channel';
    case AFTER_ADD_TAG = 'after-add-tag';
    case BEFORE_ACTION = 'before-action';
    case STATUS_TRANSITION = 'status-transition';
    case AFTER_UPLOAD = 'after-upload';
    case HANDOFF = 'handoff';
    case FAKE_CONTEXT = 'fake-context';
    case UPDATE_USER_PROFILE = 'update-user-profile';
    case DECODE = 'decode';

    case CONTACT_SAVED = 'contact-saved';
    case TRIGGER_AI = 'trigger-ai';
    case AGENT_REACHED_OUT = 'agent-reached-out';
    case CUSTOMER_RESPONDED = 'customer-responded';
    case LEAD_FIRST_ANSWERED = 'lead-first-answered';
    case AFTER_LEGACY_FEED = 'after-legacy-feed';
    case SUBSCRIPTION_LIFECYCLE = 'subscription-lifecycle';
    case FOLLOW_UP_PROMPT = 'follow-up-prompt';
    case AFTER_FOLLOW_UP = 'after-follow-up';
    /**
     * A record edited by an agent's tool (AnnouncesAgentEdits). Kept apart from UPDATED, which a person's
     * own edit through a mutation fires, so rules that should react only to agent edits can.
     */
    case AGENT_UPDATED = 'agent-updated';
    case DEBUG = 'debug';
    case NOTIFICATION = 'notify';
    case AFTER_ONBOARDING = 'after-onboarding';
    case AFTER_ADDING_MESSAGE_TO_GROUP_CHANNEL = 'after-adding-message-to-group-channel';
    case AFTER_ADDING_MESSAGE_TO_AGENT_CHANNEL = 'after-adding-message-to-agent-channel';
    case AFTER_CONFIGURATION = 'after-configuration';
    case AFTER_MERGE = 'after-merge';
    case PEOPLE_CLASSIFIED = 'people-classified';
    case EVENT_VERSIONS_WORKFLOW = 'event-versions-workflow';

    case VARIANT_CHANNEL_SAVED = 'variant-channel-saved';

    case APPROVAL_REQUESTED = 'approval-requested';
    case APPROVAL_STEP_COMPLETED = 'approval-step-completed';
    case APPROVAL_UNASSIGNED = 'approval-unassigned';
    case APPROVAL_EXPIRED = 'approval-expired';
    case APPROVAL_CANCELLED = 'approval-cancelled';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case CORPORATE_APPLICATION_APPROVED = 'corporate-application-approved';
    case PASS_SCAN_REQUESTED = 'pass-scan-requested';
    case PASS_SCANNED = 'pass-scanned';

    /**
     * Get the enum case by its value.
     */
    public static function fromString(string $value): self
    {
        foreach (self::cases() as $case) {
            if ($case->value === $value) {
                return $case;
            }
        }

        throw new InvalidArgumentException("No WorkflowEnum case found for value: {$value}");
    }
}
