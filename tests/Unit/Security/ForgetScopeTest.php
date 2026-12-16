<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Security;

use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Security\ApiStudioAction;
use Nowo\ApiStudioBundle\Security\ApiStudioAuthorization;
use Nowo\ApiStudioBundle\Tests\Support\IdOnlyPermissionChecker;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * 1.29 (audit ZKZ-I-2): the request's visible ids are memoised; a workspace the request created afterwards (its id
 * granted by a host listener) is visible only once {@see ApiStudioAuthorization::forgetScope()} dropped the memo.
 */
final class ForgetScopeTest extends TestCase
{
    public function testANewIdIsVisibleOnlyAfterTheMemoisedScopeIsForgotten(): void
    {
        $checker                     = new IdOnlyPermissionChecker();
        $checker->visible            = [7];
        $checker->grants['|u:alice'] = [7 => ['workspace.import'], 8 => ['workspace.import']];
        $tokens                      = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('alice', null), 'main'));
        $authorization = new ApiStudioAuthorization($checker, null, $tokens, new RequestStack([new Request()]));
        $existing      = $this->workspace(7);
        $created       = $this->workspace(8);

        self::assertTrue($authorization->can(ApiStudioAction::WorkspaceImport, $existing));
        self::assertFalse($authorization->can(ApiStudioAction::WorkspaceImport, $created));

        // The host grants the new workspace (as ApiWorkspaceCreatedEvent's listener would): the memo still hides it.
        $checker->visible = [7, 8];
        self::assertFalse($authorization->scope()->contains($created));
        self::assertFalse($authorization->can(ApiStudioAction::WorkspaceImport, $created));

        $authorization->forgetScope();
        self::assertTrue($authorization->scope()->contains($created));
        self::assertTrue($authorization->can(ApiStudioAction::WorkspaceImport, $created));
        self::assertTrue($authorization->can(ApiStudioAction::WorkspaceImport, $existing));
    }

    public function testWithoutARequestForgettingIsANoOp(): void
    {
        $checker          = new IdOnlyPermissionChecker();
        $checker->visible = [7];
        $authorization    = new ApiStudioAuthorization($checker);

        $authorization->forgetScope();
        self::assertTrue($authorization->scope()->contains($this->workspace(7)));
        self::assertFalse($authorization->scope()->contains($this->workspace(8)));
    }

    private function workspace(int $id): ApiWorkspace
    {
        $workspace = new ApiWorkspace('W', 'w' . $id);
        (new ReflectionProperty(ApiWorkspace::class, 'id'))->setValue($workspace, $id);

        return $workspace;
    }
}
