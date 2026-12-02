<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Event;

use ArrayObject;
use InvalidArgumentException;
use LogicException;
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Event\ApiWorkspaceMoveCheckEvent;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 1.26.0 (AS-LIMITS-1): the limit check events and their refusal.
 */
final class LimitCheckEventsTest extends TestCase
{
    public function testServiceCreateCheckCarriesIdsOnlyAndIsAllowedByDefault(): void
    {
        $tenant = new ApiStudioTenant('organization', 'org-1');
        $event  = new ApiServiceCreateCheckEvent(7, $tenant, 3, ApiServiceCreateCheckEvent::SOURCE_SEED, 'u:alice', 'project-9');

        self::assertSame(7, $event->workspaceId);
        self::assertSame($tenant, $event->tenant);
        self::assertSame(3, $event->count);
        self::assertSame('seed', $event->source);
        self::assertSame('u:alice', $event->actorId);
        self::assertSame('project-9', $event->scope);
        self::assertFalse($event->isDenied());
        self::assertNull($event->getReason());
        self::assertFalse($event->isPropagationStopped());
    }

    public function testRunCheckCarriesIdsOnly(): void
    {
        $event = new ApiRequestRunCheckEvent(11, 5, 7, ApiStudioTenant::instance(), null, ApiRequestRunCheckEvent::SOURCE_CONSOLE);

        self::assertSame([11, 5, 7, '', null, 'console'], [$event->endpointId, $event->serviceId, $event->workspaceId, $event->tenant->key(), $event->actorId, $event->source]);
        self::assertFalse($event->isDenied());
    }

    public function testDenyRecordsTheCodeAndStopsPropagation(): void
    {
        $create = new ApiServiceCreateCheckEvent(1, ApiStudioTenant::instance(), 1, ApiServiceCreateCheckEvent::SOURCE_NEW_SERVICE);
        $create->deny('plan_limit');
        self::assertTrue($create->isDenied());
        self::assertSame('plan_limit', $create->getReason());
        self::assertTrue($create->isPropagationStopped());

        $run = new ApiRequestRunCheckEvent(1, null, null, ApiStudioTenant::instance(), null, ApiRequestRunCheckEvent::SOURCE_SCRIPT);
        $run->deny();
        self::assertSame('denied', $run->getReason());
        self::assertTrue($run->isPropagationStopped());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidReasons(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['Plan'];
        yield 'space' => ['plan limit'];
        yield 'too long' => [str_repeat('a', 65)];
        yield 'trailing newline' => ["plan\n"];
    }

    #[DataProvider('invalidReasons')]
    public function testDenyRejectsAReasonThatIsNotAShortCode(string $reason): void
    {
        $event = new ApiRequestRunCheckEvent(1, null, null, ApiStudioTenant::instance(), null, ApiRequestRunCheckEvent::SOURCE_CONSOLE);

        try {
            $event->deny($reason);
            self::fail('An invalid code must be refused.');
        } catch (InvalidArgumentException) {
            self::assertFalse($event->isDenied());
        }
    }

    public function testDeniedExceptionHasAFixedMessageAndTheTranslationKey(): void
    {
        $create = new ApiStudioLimitDeniedException(ApiStudioLimitDeniedException::CHECK_SERVICE_CREATE, 'plan_limit');
        self::assertSame('service_create', $create->check);
        self::assertSame('plan_limit', $create->reason);
        self::assertSame('limit.service_create_denied', $create->messageKey());
        self::assertStringContainsString('service was not created', $create->getMessage());
        self::assertStringNotContainsString('plan_limit', $create->getMessage());

        $run = new ApiStudioLimitDeniedException(ApiStudioLimitDeniedException::CHECK_REQUEST_RUN, 'quota');
        self::assertSame('limit.request_run_denied', $run->messageKey());
        self::assertStringContainsString('request was not sent', $run->getMessage());

        $move = new ApiStudioLimitDeniedException(ApiStudioLimitDeniedException::CHECK_WORKSPACE_MOVE, 'plan_limit');
        self::assertSame('limit.workspace_move_denied', $move->messageKey());
        self::assertStringContainsString('workspace was not moved', $move->getMessage());
    }

    /**
     * Beacon Q4: serviceCount() is lazy (the counter runs on the first call only) and needs the write unit's manager.
     */
    public function testServiceCountIsLazyAndCountedOnce(): void
    {
        /** @var ArrayObject<int, string> $calls */
        $calls  = new ArrayObject();
        $create = new ApiServiceCreateCheckEvent(1, ApiStudioTenant::instance(), 1, ApiServiceCreateCheckEvent::SOURCE_NEW_SERVICE, counter: static function () use ($calls): int {
            $calls->append('create');

            return 4;
        });
        self::assertSame([], $calls->getArrayCopy());
        self::assertSame(4, $create->serviceCount());
        self::assertSame(4, $create->serviceCount());

        $move = new ApiWorkspaceMoveCheckEvent(7, ApiStudioTenant::instance(), new ApiStudioTenant('org', 'beta'), null, 'project:a', 2, ApiWorkspaceMoveCheckEvent::SOURCE_TENANT_MOVE, null, static function () use ($calls): int {
            $calls->append('move');

            return 9;
        });
        self::assertSame(9, $move->serviceCount());
        self::assertSame(9, $move->serviceCount());
        self::assertSame(['create', 'move'], $calls->getArrayCopy());
    }

    public function testServiceCountWithoutAManagerIsALogicError(): void
    {
        foreach ([
            new ApiServiceCreateCheckEvent(1, ApiStudioTenant::instance(), 1, ApiServiceCreateCheckEvent::SOURCE_SEED),
            new ApiWorkspaceMoveCheckEvent(7, ApiStudioTenant::instance(), ApiStudioTenant::instance(), null, null, 0, ApiWorkspaceMoveCheckEvent::SOURCE_SCOPE_MOVER),
        ] as $event) {
            try {
                $event->serviceCount();
                self::fail('Expected a logic error.');
            } catch (LogicException $e) {
                self::assertStringContainsString('without the entity manager', $e->getMessage());
            }
        }
    }

    public function testMoveCheckCarriesIdsOnlyAndCanBeDenied(): void
    {
        $from  = new ApiStudioTenant('org', 'acme');
        $to    = new ApiStudioTenant('org', 'beta');
        $event = new ApiWorkspaceMoveCheckEvent(7, $from, $to, 'project:a', null, 3, ApiWorkspaceMoveCheckEvent::SOURCE_SCOPE_MOVER, 'u:host');

        self::assertSame([7, 'org:acme', 'org:beta', 'project:a', null, 3, 'scope_mover', 'u:host'], [$event->workspaceId, $event->fromTenant->key(), $event->toTenant->key(), $event->fromScope, $event->toScope, $event->movedServices, $event->source, $event->actorId]);
        self::assertFalse($event->isDenied());
        $event->deny('plan_limit');
        self::assertSame('plan_limit', $event->getReason());
        self::assertTrue($event->isPropagationStopped());
    }
}
