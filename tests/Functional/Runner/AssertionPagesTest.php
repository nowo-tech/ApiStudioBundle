<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Tests\Functional\Runner;

use Nowo\ApiStudioBundle\Entity\ApiAssertion;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

use function json_decode;
use function sprintf;

/**
 * 1.27.0 (spec 004 US1): the assertions of an endpoint — list, create (validated, limited per endpoint under the
 * endpoint row lock), edit (row version), delete (CSRF) — and their results in the console's execute answer.
 */
final class AssertionPagesTest extends RunnerTestCase
{
    public function testListCreateEditDelete(): void
    {
        $crawler = $this->client->request('GET', $this->assertionsUrl());
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('[data-testid="api-studio-assertions-list"] tbody tr'), 'disabled ones are listed too');
        self::assertStringContainsString('Status code', $crawler->text());

        $crawler = $this->client->request('GET', $this->assertionsUrl('', $this->run['fail']));
        self::assertStringContainsString('No assertions yet.', $crawler->text());

        $crawler = $this->client->request('GET', $this->assertionsUrl('/new', $this->run['fail']));
        $this->client->submit($crawler->filter('form[name="api_assertion_form"]')->form([
            'api_assertion_form[type]'     => 'header',
            'api_assertion_form[target]'   => 'X-Request-Id',
            'api_assertion_form[operator]' => 'exists',
        ]));
        self::assertResponseRedirects($this->assertionsUrl('', $this->run['fail']));
        $assertion = $this->entityManager()->getRepository(ApiAssertion::class)->findOneBy(['target' => 'X-Request-Id']);
        self::assertInstanceOf(ApiAssertion::class, $assertion);
        $id = (int) $assertion->getId();

        $crawler = $this->client->request('GET', $this->assertionsUrl(sprintf('/%d/edit', $id), $this->run['fail']));
        $this->client->submit($crawler->filter('form[name="api_assertion_form"]')->form(['api_assertion_form[target]' => 'X-Trace']));
        self::assertResponseRedirects();
        $this->entityManager()->clear();
        self::assertSame('X-Trace', $this->entityManager()->find(ApiAssertion::class, $id)?->getTarget());

        $crawler = $this->client->request('GET', $this->assertionsUrl(sprintf('/%d/edit', $id), $this->run['fail']));
        $this->client->submit($crawler->filter('dialog[data-nowo-ui-confirm] form[action$="/delete"]')->form());
        self::assertResponseRedirects($this->assertionsUrl('', $this->run['fail']));
        $this->entityManager()->clear();
        self::assertNull($this->entityManager()->find(ApiAssertion::class, $id));
    }

    public function testInvalidDefinitionsAreFormErrors(): void
    {
        $cases = [
            ['status', '', 'contains', '200', 'This operator cannot be used with this check.'],
            ['json_path', '$.a[?(@.b)]', 'exists', '', 'This JSONPath is not supported'],
            ['header', '', 'exists', '', 'This check needs a target.'],
            ['body', '', 'matches', '(', 'This is not a valid regular expression.'],
            ['json_schema', '', 'valid', '{"$ref":"https://x.test/s.json"}', 'Only local references'],
        ];
        foreach ($cases as [$type, $target, $operator, $expected, $message]) {
            $crawler = $this->client->request('GET', $this->assertionsUrl('/new'));
            $this->client->submit($crawler->filter('form[name="api_assertion_form"]')->form([
                'api_assertion_form[type]'     => $type,
                'api_assertion_form[target]'   => $target,
                'api_assertion_form[operator]' => $operator,
                'api_assertion_form[expected]' => $expected,
            ]));
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString($message, (string) $this->client->getResponse()->getContent());
        }
        self::assertSame(3, $this->entityManager()->getRepository(ApiAssertion::class)->count(['endpoint' => $this->run['json']]));
    }

    public function testTheLimitPerEndpointIsKeptUnderTheEndpointLock(): void
    {
        // The json endpoint holds 3 assertions (one disabled): the limit of the "runner" kernel is 3.
        $crawler = $this->client->request('GET', $this->assertionsUrl('/new'));
        $this->client->submit($crawler->filter('form[name="api_assertion_form"]')->form([
            'api_assertion_form[type]'     => 'response_time',
            'api_assertion_form[operator]' => 'less_than',
            'api_assertion_form[expected]' => '500',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This endpoint already has 3 assertions. Nothing was saved.', (string) $this->client->getResponse()->getContent());
        $this->entityManager()->clear();
        self::assertSame(3, $this->entityManager()->getRepository(ApiAssertion::class)->count(['endpoint' => $this->run['json']]));
    }

    public function testAnOlderTabIsRefused(): void
    {
        $id     = $this->assertionId('//s:Code');
        $url    = $this->assertionsUrl(sprintf('/%d/edit', $id), $this->run['xml']);
        $first  = $this->client->request('GET', $url)->filter('form[name="api_assertion_form"]')->form();
        $second = $this->client->request('GET', $url)->filter('form[name="api_assertion_form"]')->form();

        $this->client->submit($first, ['api_assertion_form[expected]' => '8']);
        self::assertResponseRedirects();
        $this->client->submit($second, ['api_assertion_form[expected]' => '9']);
        self::assertResponseStatusCodeSame(409);
        $this->entityManager()->clear();
        self::assertSame('8', $this->entityManager()->find(ApiAssertion::class, $id)?->getExpected());
    }

    public function testScopeAndCsrf(): void
    {
        $this->client->catchExceptions(true);
        $id = $this->assertionId('//s:Code');
        // The assertion of another endpoint, an endpoint of another service, a service of another workspace: 404.
        $this->client->request('GET', $this->assertionsUrl(sprintf('/%d/edit', $id)));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/endpoints/%d/assertions', $this->run['empty'], $this->run['json'])));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->workspaceUrl(sprintf('/services/%d/endpoints/%d/assertions', $this->run['service'], $this->run['json'])));
        self::assertResponseStatusCodeSame(404);

        $this->client->catchExceptions(false);
        $this->expectException(AccessDeniedException::class);
        $this->client->request('POST', $this->assertionsUrl(sprintf('/%d/delete', $id), $this->run['xml']), ['_token' => 'forged']);
    }

    public function testAForgedCsrfTokenSavesNothing(): void
    {
        // Audit ZIC-6: create and edit need the form's CSRF token.
        $crawler = $this->client->request('GET', $this->assertionsUrl('/new', $this->run['fail']));
        $this->client->submit($crawler->filter('form[name="api_assertion_form"]')->form([
            'api_assertion_form[type]'     => 'header',
            'api_assertion_form[target]'   => 'X-Forged',
            'api_assertion_form[operator]' => 'exists',
            'api_assertion_form[_token]'   => 'forged',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->entityManager()->getRepository(ApiAssertion::class)->count(['target' => 'X-Forged']));

        $id      = $this->assertionId('//s:Code');
        $crawler = $this->client->request('GET', $this->assertionsUrl(sprintf('/%d/edit', $id), $this->run['xml']));
        $this->client->submit($crawler->filter('form[name="api_assertion_form"]')->form([
            'api_assertion_form[expected]' => '99',
            'api_assertion_form[_token]'   => 'forged',
        ]));
        self::assertResponseStatusCodeSame(422);
        $this->entityManager()->clear();
        self::assertSame('7', $this->entityManager()->find(ApiAssertion::class, $id)?->getExpected());
    }

    public function testACostlyXPathIsAFormError(): void
    {
        // Audit ZIC-1: quadratic XPath is refused when saved.
        $crawler = $this->client->request('GET', $this->assertionsUrl('/new', $this->run['fail']));
        $this->client->submit($crawler->filter('form[name="api_assertion_form"]')->form([
            'api_assertion_form[type]'     => 'xpath',
            'api_assertion_form[target]'   => '//a[following::b]',
            'api_assertion_form[operator]' => 'exists',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This XPath is too costly to evaluate', (string) $this->client->getResponse()->getContent());
    }

    public function testTheConsoleAnswerCarriesTheResults(): void
    {
        $crawler = $this->client->request('GET', $this->runsUrl(sprintf('/services/%d/endpoints/%d', $this->run['service'], $this->run['json'])));
        self::assertCount(1, $crawler->filter('[data-testid="api-studio-assertions"]'), 'the console links its assertions');
        $token = (string) $crawler->filter('#api-studio-tester')->attr('data-csrf-token');

        $this->client->request('POST', '/api-studio/execute/' . $this->run['json'], server: ['HTTP_X_CSRF_TOKEN' => $token, 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseIsSuccessful();
        /** @var array{assertions: list<array{type: string, passed: bool}>} $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame([['status', true], ['json_path', true]], [[$data['assertions'][0]['type'], $data['assertions'][0]['passed']], [$data['assertions'][1]['type'], $data['assertions'][1]['passed']]]);

        // Without assertions the key is absent (as with the runner off).
        $this->client->request('POST', '/api-studio/execute/' . $this->run['fail'], server: ['HTTP_X_CSRF_TOKEN' => $token, 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertArrayNotHasKey('assertions', (array) json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    private function assertionId(string $target): int
    {
        $assertion = $this->entityManager()->getRepository(ApiAssertion::class)->findOneBy(['target' => $target]);
        self::assertInstanceOf(ApiAssertion::class, $assertion);
        self::assertInstanceOf(ApiEndpoint::class, $assertion->getEndpoint());

        return (int) $assertion->getId();
    }
}
