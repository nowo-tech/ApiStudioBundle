<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Unit\Controller;

use Nowo\ApiStudioBundle\Controller\ScriptSendRequestController;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Event\ApiRequestRunCheckEvent;
use Nowo\ApiStudioBundle\Repository\ApiEndpointRepository;
use Nowo\ApiStudioBundle\Script\ScriptRequestSender;
use Nowo\ApiStudioBundle\Security\ApiStudioAccessPolicy;
use Nowo\ApiStudioBundle\Security\ApiStudioAuthorization;
use Nowo\ApiStudioBundle\Security\ExecutionUrlValidator;
use Nowo\ApiStudioBundle\Service\ApiStudioLimitGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

use function json_decode;

/**
 * Spec 003 (1.15): pm.sendRequest endpoint in sandbox mode (token, endpoint, payload, guarded send).
 */
final class ScriptSendRequestControllerTest extends TestCase
{
    public function testSendsAndAnswersTheResponse(): void
    {
        $response = $this->controller(true)->send($this->request('{"url":"https://93.184.215.14/a","method":"GET"}'), 3);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(204, json_decode((string) $response->getContent(), true)['response']['code']);
    }

    public function testRefusals(): void
    {
        self::assertSame(404, (new ScriptSendRequestController($this->endpoints(null), $this->sender(), null, 'inline'))->send($this->request('{}'), 3)->getStatusCode());
        self::assertSame(403, $this->controller(false)->send($this->request('{}'), 3)->getStatusCode());
        self::assertSame(404, $this->controller(true, null)->send($this->request('{}'), 3)->getStatusCode());
        self::assertSame(400, $this->controller(true)->send($this->request('not json'), 3)->getStatusCode());
        $guarded = $this->controller(true)->send($this->request('{"url":"http://127.0.0.1/"}'), 3);
        self::assertSame(422, $guarded->getStatusCode());
        self::assertStringContainsString('not allowed', (string) $guarded->getContent());
    }

    /**
     * 1.26.0 (AS-LIMITS-1): a run refused by ApiRequestRunCheckEvent is not sent: 403 `{error, code}`, the message
     * translated when the locator has a translator, English otherwise.
     */
    public function testARefusedRunIsNotSent(): void
    {
        $dispatcher = new EventDispatcher();
        $sources    = [];
        $dispatcher->addListener(ApiRequestRunCheckEvent::class, static function (ApiRequestRunCheckEvent $event) use (&$sources): void {
            $sources[] = $event->source;
            $event->deny('runs_exhausted');
        });
        $sent       = 0;
        $controller = $this->controller(true, sender: new ScriptRequestSender(new MockHttpClient(static function () use (&$sent): MockResponse {
            ++$sent;

            return new MockResponse('', ['http_code' => 204]);
        }), new ExecutionUrlValidator([])), limits: new ApiStudioLimitGuard($dispatcher));

        $response = $controller->send($this->request('{"url":"https://93.184.215.14/a"}'), 3);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['error' => 'The request was not sent: a limit of the account was reached.', 'code' => 'runs_exhausted'], json_decode((string) $response->getContent(), true));
        self::assertSame(0, $sent);
        self::assertSame(['script'], $sources);

        $translator = new Translator('es');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['limit.request_run_denied' => 'No se ha enviado.'], 'es', 'NowoApiStudioBundle');
        $translated = $this->controller(true, limits: new ApiStudioLimitGuard($dispatcher), translator: $translator)->send($this->request('{"url":"https://93.184.215.14/a"}'), 3);
        self::assertSame(['error' => 'No se ha enviado.', 'code' => 'runs_exhausted'], json_decode((string) $translated->getContent(), true));
    }

    public function testAnAllowedRunIsSent(): void
    {
        $dispatcher = new EventDispatcher();
        $asked      = 0;
        $dispatcher->addListener(ApiRequestRunCheckEvent::class, static function () use (&$asked): void {
            ++$asked;
        });

        $response = $this->controller(true, limits: new ApiStudioLimitGuard($dispatcher))->send($this->request('{"url":"https://93.184.215.14/a"}'), 3);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $asked);
    }

    private function controller(bool $validToken, ?ApiEndpoint $endpoint = new ApiEndpoint('E', 'e'), ?ScriptRequestSender $sender = null, ?ApiStudioLimitGuard $limits = null, ?Translator $translator = null): ScriptSendRequestController
    {
        if ($endpoint instanceof ApiEndpoint) {
            $workspace = new ApiWorkspace('W', 'w');
            $service   = new ApiService('S', 's');
            $workspace->addService($service);
            $endpoint->setService($service);
        }
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn($validToken);
        $container = new Container();
        // 1.16 (SY-L2): the trait fails closed without them; the defaults grant everything and answer 403.
        $container->set(ApiStudioAuthorization::class, new ApiStudioAuthorization());
        $container->set(ApiStudioAccessPolicy::class, new ApiStudioAccessPolicy());
        $container->set('security.csrf.token_manager', $csrf);
        if ($translator instanceof Translator) {
            $container->set('translator', $translator);
        }
        $controller = new ScriptSendRequestController($this->endpoints($endpoint), $sender ?? $this->sender(), null, 'sandbox', $limits);
        $controller->setContainer($container);

        return $controller;
    }

    private function endpoints(?ApiEndpoint $endpoint): ApiEndpointRepository
    {
        $repository = $this->createStub(ApiEndpointRepository::class);
        $repository->method('find')->willReturn($endpoint);

        return $repository;
    }

    private function sender(): ScriptRequestSender
    {
        return new ScriptRequestSender(new MockHttpClient(new MockResponse('', ['http_code' => 204])), new ExecutionUrlValidator([]));
    }

    private function request(string $content): Request
    {
        return Request::create('/scripts/send-request/3', 'POST', server: ['HTTP_X_CSRF_TOKEN' => 't'], content: $content);
    }
}
