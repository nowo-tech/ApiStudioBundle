<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\ApiStudioBundle\Doctrine\ApiStudioWriteUnit;
use Nowo\ApiStudioBundle\Entity\ApiEndpoint;
use Nowo\ApiStudioBundle\Entity\ApiEndpointTranslation;
use Nowo\ApiStudioBundle\Entity\ApiEnvironment;
use Nowo\ApiStudioBundle\Entity\ApiEnvironmentVariable;
use Nowo\ApiStudioBundle\Entity\ApiRequestExample;
use Nowo\ApiStudioBundle\Entity\ApiResponseExample;
use Nowo\ApiStudioBundle\Entity\ApiService;
use Nowo\ApiStudioBundle\Entity\ApiWorkspace;
use Nowo\ApiStudioBundle\Enum\ApiProtocol;
use Nowo\ApiStudioBundle\Enum\AuthType;
use Nowo\ApiStudioBundle\Enum\HttpMethod;
use Nowo\ApiStudioBundle\Event\ApiServiceCreateCheckEvent;
use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Repository\ApiServiceRepository;
use Nowo\ApiStudioBundle\Repository\ApiWorkspaceRepository;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenant;
use Nowo\ApiStudioBundle\Tenancy\ApiStudioTenantContext;

/**
 * Seeds reference API catalog: JSONPlaceholder, LinkedIn, Google Translate, Catastro SOAP, etc.
 */
final class DemoSeedService
{
    /** Slugs of the services the demo workspace holds (1.26.0: counted for ApiServiceCreateCheckEvent). */
    public const SERVICE_SLUGS = ['jsonplaceholder', 'linkedin', 'google_translate', 'catastro_soap', 'catastro_callejero_soap', 'catastro_rest'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ApiWorkspaceRepository $workspaceRepository,
        private readonly ApiServiceRepository $serviceRepository,
        private readonly ?ApiStudioTenantContext $tenantContext = null,
        /** 1.26.0 (AS-LIMITS-1): ApiServiceCreateCheckEvent before anything is written; null = no check. */
        private readonly ?ApiStudioLimitGuard $limits = null,
    ) {
    }

    /**
     * @throws ApiStudioLimitDeniedException when ApiServiceCreateCheckEvent refuses the services the demo would add
     *                                       (1.26.0); nothing was written (not even the `$fresh` removal)
     */
    public function seed(bool $fresh = false): void
    {
        // 1.26.0: one write unit, so the limit check (and its locked serviceCount()) runs inside it.
        ApiStudioWriteUnit::run($this->entityManager, function () use ($fresh): void {
            $this->checkServiceLimit($fresh);
            if ($fresh) {
                // With tenancy only the current tenant's workspaces are removed.
                foreach ($this->workspaceRepository->findBy($this->tenantCriteria()) as $existing) {
                    $this->entityManager->remove($existing);
                }

                $this->entityManager->flush();
            }

            $workspace = $this->ensureReferenceWorkspace();
            $this->ensureEnvironments($workspace);

            $this->seedJsonPlaceholder($workspace);
            $this->seedLinkedIn($workspace);
            $this->seedGoogleTranslate($workspace);
            $this->seedCatastroSoap($workspace);
            $this->seedCatastroRest($workspace);
        }, $this->limits?->asksChecks() === true);
    }

    /**
     * 1.26.0 (AS-LIMITS-1): asks for the demo services that do not exist yet (all of them with `$fresh`, which removes
     * the tenant's workspaces first), before anything is removed or written.
     */
    private function checkServiceLimit(bool $fresh): void
    {
        if (!$this->limits instanceof ApiStudioLimitGuard) {
            return;
        }

        $workspace = $fresh ? null : $this->workspaceRepository->findOneBy(['slug' => 'demo'] + $this->tenantCriteria());
        $missing   = 0;
        foreach (self::SERVICE_SLUGS as $slug) {
            $missing += $workspace instanceof ApiWorkspace && $this->serviceRepository->findOneBy(['workspace' => $workspace, 'slug' => $slug]) instanceof ApiService ? 0 : 1;
        }
        $tenant = $this->tenantContext?->current() ?? ApiStudioTenant::instance();
        $this->limits->checkServiceCreateFor($workspace?->getId(), $tenant, null, $missing, ApiServiceCreateCheckEvent::SOURCE_DEMO_SEED, $this->entityManager);
    }

    private function ensureReferenceWorkspace(): ApiWorkspace
    {
        $workspace = $this->workspaceRepository->findOneBy(['slug' => 'demo'] + $this->tenantCriteria());
        if ($workspace instanceof ApiWorkspace) {
            $workspace->setName('APIs de referencia');
            $workspace->setDescription(
                'Catálogo demo con APIs públicas documentadas: JSONPlaceholder (ejecutable), '
                . 'LinkedIn, Google Cloud Translation, Sede Electrónica del Catastro (REST y SOAP). '
                . 'Las credenciales son placeholders — sustitúyelas en Entornos antes de probar servicios reales.',
            );

            return $workspace;
        }

        $workspace = (new ApiWorkspace('APIs de referencia', 'demo'))->assignTenant($this->tenantContext?->current() ?? ApiStudioTenant::instance());
        // @igor-ignore - New Doctrine entity built by the seeder; not a shared service.
        $workspace->setDescription(
            'Catálogo demo con APIs públicas documentadas: JSONPlaceholder, LinkedIn, Google Translate, Catastro.',
        );
        $this->entityManager->persist($workspace);

        return $workspace;
    }

    /**
     * Doctrine criteria of the current tenant (empty without tenancy: the columns are not mapped).
     *
     * @return array<string, string>
     */
    private function tenantCriteria(): array
    {
        if ($this->tenantContext?->isEnabled() !== true) {
            return [];
        }

        $tenant = $this->tenantContext->current();

        return ['tenantType' => $tenant->type, 'tenantId' => $tenant->id];
    }

    private function ensureEnvironments(ApiWorkspace $workspace): void
    {
        if ($workspace->getEnvironments()->isEmpty()) {
            $sandbox = new ApiEnvironment('Sandbox', 'sandbox');
            $sandbox->setIsDefault(true);
            $this->addEnvironmentVariables($sandbox);
            $workspace->addEnvironment($sandbox);

            $production = new ApiEnvironment('Production', 'production');
            $this->addEnvironmentVariables($production);
            $workspace->addEnvironment($production);

            return;
        }

        // Re-seeding adds reference variables introduced by newer seeds (existing keys are never overwritten).
        foreach ($workspace->getEnvironments() as $environment) {
            $this->addEnvironmentVariables($environment);
        }
    }

    private function addEnvironmentVariables(ApiEnvironment $environment): void
    {
        $variables = [
            ['jsonplaceholder_base_url', 'https://jsonplaceholder.typicode.com', false, 'Base URL JSONPlaceholder (pública, sin auth)'],
            ['linkedin_api_base', 'https://api.linkedin.com', false, 'LinkedIn API v2 root'],
            ['linkedin_access_token', 'YOUR_LINKEDIN_OAUTH2_ACCESS_TOKEN', true, 'OAuth 2.0 access token (Marketing/Sign In products)'],
            ['google_translate_base', 'https://translation.googleapis.com', false, 'Google Cloud Translation API'],
            ['google_api_key', 'YOUR_GOOGLE_CLOUD_API_KEY', true, 'API key con Translation API habilitada'],
            ['catastro_soap_wsdl', 'https://ovc.catastro.meh.es/ovcservweb/ovcswlocalizacionrc/ovccoordenadas.asmx?WSDL', false, 'WSDL OVCCoordenadas — consulta por coordenadas'],
            ['catastro_callejero_wsdl', 'https://ovc.catastro.meh.es/ovcservweb/ovcswlocalizacionrc/ovccallejero.asmx?WSDL', false, 'WSDL OVCCallejero — datos descriptivos por referencia catastral'],
            ['catastro_rest_base', 'https://ovc.catastro.meh.es/ovcservweb/OVCSWLocalizacionRC/OVCCoordenadas.asmx', false, 'Endpoint catastro (legacy ASMX, documentación REST-like en demo)'],
            ['catastro_srs', 'EPSG:4326', false, 'Sistema de referencia espacial (WGS84)'],
        ];

        foreach ($variables as [$key, $value, $secret, $description]) {
            if ($this->hasVariable($environment, $key)) {
                continue;
            }

            $variable = new ApiEnvironmentVariable($key, $value);
            $variable->setSecret($secret);
            $variable->setDescription($description);
            $environment->addVariable($variable);
        }
    }

    private function hasVariable(ApiEnvironment $environment, string $key): bool
    {
        foreach ($environment->getVariables() as $variable) {
            if ($variable->getVariableKey() === $key) {
                return true;
            }
        }

        return false;
    }

    private function seedJsonPlaceholder(ApiWorkspace $workspace): void
    {
        $service = $this->ensureService($workspace, 'jsonplaceholder', static function (ApiService $service): void {
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setName('JSONPlaceholder');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setDescription(
                'API REST pública de prueba. Ideal para ejecutar peticiones reales desde el tester sin credenciales.',
            );
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setBaseUrl('{{jsonplaceholder_base_url}}');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setProtocol(ApiProtocol::Rest);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setAuthType(AuthType::None);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setDefaultHeaders(['Accept' => 'application/json']);
        });

        $this->ensureEndpoint($service, 'list_posts', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('List posts');
            $endpoint->setMethod(HttpMethod::Get);
            $endpoint->setPath('/posts');
            $endpoint->setContentType('application/json');
            $endpoint->setSortOrder(10);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'List posts',
                    'description' => 'Returns all posts. Supports optional filters via query string in real API variants.',
                    'notes'       => 'Demo: fully executable against jsonplaceholder.typicode.com',
                ],
                'es' => [
                    'title'       => 'Listar publicaciones',
                    'description' => 'Devuelve todas las publicaciones de ejemplo.',
                    'notes'       => 'Demo ejecutable sin credenciales.',
                ],
            ]);

            $this->addResponseExample($endpoint, '200 OK — array', 200, <<<'JSON'
[
  {
    "userId": 1,
    "id": 1,
    "title": "sunt aut facere repellat provident occaecati excepturi optio reprehenderit",
    "body": "quia et suscipit suscipit recusandae consequuntur expedita et cum reprehenderit molestiae ut ut quas totam"
  },
  {
    "userId": 1,
    "id": 2,
    "title": "qui est esse",
    "body": "est rerum tempore vitae sequi sint nihil reprehenderit dolor beatae ea dolores neque"
  }
]
JSON);
        });

        $this->ensureEndpoint($service, 'create_post', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('Create post');
            $endpoint->setMethod(HttpMethod::Post);
            $endpoint->setPath('/posts');
            $endpoint->setContentType('application/json');
            $endpoint->setSortOrder(20);
            $endpoint->setRequestBodyTemplate(<<<'JSON'
{
  "title": "Mi publicación de prueba",
  "body": "Contenido generado desde API Studio demo.",
  "userId": 1
}
JSON);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'Create post',
                    'description' => 'Simulates creating a post. Responds with 201 and fake id 101.',
                ],
                'es' => [
                    'title'       => 'Crear publicación',
                    'description' => 'Simula la creación de una publicación. Responde 201 con id ficticio.',
                ],
            ]);

            $this->addRequestExample($endpoint, 'Minimal JSON body', <<<'JSON'
{
  "title": "foo",
  "body": "bar",
  "userId": 1
}
JSON);

            $this->addResponseExample($endpoint, '201 Created', 201, <<<'JSON'
{
  "title": "foo",
  "body": "bar",
  "userId": 1,
  "id": 101
}
JSON);
        });
    }

    private function seedLinkedIn(ApiWorkspace $workspace): void
    {
        $service = $this->ensureService($workspace, 'linkedin', static function (ApiService $service): void {
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setName('LinkedIn API v2');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setDescription(
                'Documentación de referencia de LinkedIn Marketing / Sign In API. '
                . 'Requiere app en LinkedIn Developer Portal y token OAuth 2.0 con scopes adecuados.',
            );
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setBaseUrl('{{linkedin_api_base}}');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setProtocol(ApiProtocol::Rest);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setAuthType(AuthType::Bearer);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setAuthConfig(['token' => '{{linkedin_access_token}}']);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setDefaultHeaders([
                'Accept'                    => 'application/json',
                'X-Restli-Protocol-Version' => '2.0.0',
                'LinkedIn-Version'          => '202405',
            ]);
        });

        $this->ensureEndpoint($service, 'get_current_member', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('Get current member profile');
            $endpoint->setMethod(HttpMethod::Get);
            $endpoint->setPath('/v2/me');
            $endpoint->setContentType('application/json');
            $endpoint->setSortOrder(10);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'Get authenticated member profile',
                    'description' => 'Returns basic profile fields for the token owner. Scope typically: r_liteprofile or r_basicprofile (legacy).',
                    'notes'       => 'Official docs: https://learn.microsoft.com/en-us/linkedin/shared/integrations/people/profile-api',
                ],
                'es' => [
                    'title'       => 'Perfil del miembro autenticado',
                    'description' => 'Devuelve campos básicos del perfil del titular del token OAuth.',
                    'notes'       => 'Documentación oficial en Microsoft Learn (LinkedIn API).',
                ],
            ]);

            $this->addRequestExample($endpoint, 'GET without body', null, [
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer {{linkedin_access_token}}',
            ]);

            $this->addResponseExample($endpoint, '200 OK — profile', 200, <<<'JSON'
{
  "id": "AbCdEfGhIj",
  "firstName": {
    "localized": { "en_US": "Jane" },
    "preferredLocale": { "country": "US", "language": "en" }
  },
  "lastName": {
    "localized": { "en_US": "Doe" },
    "preferredLocale": { "country": "US", "language": "en" }
  },
  "profilePicture": {
    "displayImage": "urn:li:digitalmediaAsset:C4D00AAAA..."
  }
}
JSON);

            $this->addResponseExample($endpoint, '401 Unauthorized', 401, <<<'JSON'
{
  "status": 401,
  "serviceErrorCode": 65600,
  "code": "INVALID_ACCESS_TOKEN",
  "message": "Invalid access token"
}
JSON);
        });

        $this->ensureEndpoint($service, 'create_ugc_post', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('Create UGC post');
            $endpoint->setMethod(HttpMethod::Post);
            $endpoint->setPath('/v2/ugcPosts');
            $endpoint->setContentType('application/json');
            $endpoint->setSortOrder(20);
            $endpoint->setRequestBodyTemplate(<<<'JSON'
{
  "author": "urn:li:person:YOUR_MEMBER_ID",
  "lifecycleState": "PUBLISHED",
  "specificContent": {
    "com.linkedin.ugc.ShareContent": {
      "shareCommentary": {
        "text": "Publicación de prueba desde API Studio demo"
      },
      "shareMediaCategory": "NONE"
    }
  },
  "visibility": {
    "com.linkedin.ugc.MemberNetworkVisibility": "PUBLIC"
  }
}
JSON);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'Create UGC Post (share)',
                    'description' => 'Publishes a text share on behalf of the authenticated member. Requires w_member_social scope.',
                ],
                'es' => [
                    'title'       => 'Crear publicación UGC',
                    'description' => 'Publica un texto en el feed del miembro. Requiere scope w_member_social.',
                ],
            ]);

            $this->addRequestExample($endpoint, 'Text-only share', $endpoint->getRequestBodyTemplate());

            $this->addResponseExample($endpoint, '201 Created', 201, <<<'JSON'
{
  "id": "urn:li:share:7123456789012345678",
  "activity": "urn:li:activity:7123456789012345678"
}
JSON);
        });

        $this->ensureEndpoint($service, 'search_organizations', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('Search organizations');
            $endpoint->setMethod(HttpMethod::Get);
            $endpoint->setPath('/v2/organizationSearch');
            $endpoint->setContentType('application/json');
            $endpoint->setQueryParams(['q' => 'search', 'query' => 'Nowo']);
            $endpoint->setSortOrder(30);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'Organization search',
                    'description' => 'Searches organizations by keywords. Query params: q=search, query=<terms>.',
                ],
                'es' => [
                    'title'       => 'Búsqueda de organizaciones',
                    'description' => 'Busca empresas por palabras clave. Parámetros: q=search, query=<términos>.',
                ],
            ]);

            $this->addResponseExample($endpoint, '200 OK — search results', 200, <<<'JSON'
{
  "elements": [
    {
      "urn": "urn:li:organization:123456",
      "name": { "localized": { "en_US": "Example Corp" } }
    }
  ],
  "paging": { "count": 10, "start": 0, "total": 1 }
}
JSON);
        });
    }

    private function seedGoogleTranslate(ApiWorkspace $workspace): void
    {
        $service = $this->ensureService($workspace, 'google_translate', static function (ApiService $service): void {
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setName('Google Cloud Translation API');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setDescription(
                'Traducción automática v2 (REST). Habilitar Cloud Translation API en Google Cloud Console '
                . 'y usar API key o OAuth2 service account.',
            );
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setBaseUrl('{{google_translate_base}}');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setProtocol(ApiProtocol::Rest);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setAuthType(AuthType::ApiKey);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setAuthConfig([
                'header' => 'X-Goog-Api-Key',
                'value'  => '{{google_api_key}}',
            ]);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setDefaultHeaders(['Accept' => 'application/json']);
        });

        $this->ensureEndpoint($service, 'translate_text', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('Translate text');
            $endpoint->setMethod(HttpMethod::Post);
            $endpoint->setPath('/language/translate/v2');
            $endpoint->setContentType('application/json');
            $endpoint->setQueryParams(['key' => '{{google_api_key}}']);
            $endpoint->setSortOrder(10);
            $endpoint->setRequestBodyTemplate(<<<'JSON'
{
  "q": ["Hello world", "Good morning"],
  "target": "es",
  "source": "en",
  "format": "text"
}
JSON);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'Translate text (v2)',
                    'description' => 'Translates one or more strings to target language. Max 128 strings per request.',
                    'notes'       => 'Docs: https://cloud.google.com/translate/docs/reference/rest/v2/translate/translate',
                ],
                'es' => [
                    'title'       => 'Traducir texto (v2)',
                    'description' => 'Traduce una o más cadenas al idioma destino.',
                    'notes'       => 'Documentación Google Cloud Translation API v2.',
                ],
            ]);

            $this->addRequestExample($endpoint, 'EN → ES batch', $endpoint->getRequestBodyTemplate());

            $this->addResponseExample($endpoint, '200 OK — translations', 200, <<<'JSON'
{
  "data": {
    "translations": [
      { "translatedText": "Hola mundo", "detectedSourceLanguage": "en" },
      { "translatedText": "Buenos días", "detectedSourceLanguage": "en" }
    ]
  }
}
JSON);

            $this->addResponseExample($endpoint, '400 Invalid target language', 400, <<<'JSON'
{
  "error": {
    "code": 400,
    "message": "Invalid Value: target",
    "errors": [{ "message": "Invalid Value: target", "domain": "global", "reason": "invalid" }]
  }
}
JSON);
        });

        $this->ensureEndpoint($service, 'detect_language', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('Detect language');
            $endpoint->setMethod(HttpMethod::Post);
            $endpoint->setPath('/language/translate/v2/detect');
            $endpoint->setContentType('application/json');
            $endpoint->setQueryParams(['key' => '{{google_api_key}}']);
            $endpoint->setSortOrder(20);
            $endpoint->setRequestBodyTemplate(<<<'JSON'
{
  "q": ["Bonjour le monde", "Hola mundo"]
}
JSON);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'Detect language',
                    'description' => 'Detects the language of input strings.',
                ],
                'es' => [
                    'title'       => 'Detectar idioma',
                    'description' => 'Detecta el idioma de las cadenas de entrada.',
                ],
            ]);

            $this->addResponseExample($endpoint, '200 OK — detections', 200, <<<'JSON'
{
  "data": {
    "detections": [
      [{ "language": "fr", "confidence": 0.98 }],
      [{ "language": "es", "confidence": 0.99 }]
    ]
  }
}
JSON);
        });

        $this->ensureEndpoint($service, 'list_languages', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('List supported languages');
            $endpoint->setMethod(HttpMethod::Get);
            $endpoint->setPath('/language/translate/v2/languages');
            $endpoint->setQueryParams(['key' => '{{google_api_key}}', 'target' => 'es']);
            $endpoint->setSortOrder(30);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'List supported languages',
                    'description' => 'Returns BCP-47 language codes supported for translation. Optional target param localizes language names.',
                ],
                'es' => [
                    'title'       => 'Listar idiomas soportados',
                    'description' => 'Devuelve códigos de idioma BCP-47 soportados.',
                ],
            ]);

            $this->addResponseExample($endpoint, '200 OK — languages', 200, <<<'JSON'
{
  "data": {
    "languages": [
      { "language": "en", "name": "inglés" },
      { "language": "es", "name": "español" },
      { "language": "fr", "name": "francés" }
    ]
  }
}
JSON);
        });
    }

    /**
     * Catastro OVC SOAP services (ASMX, document/literal, bare parts). The endpoint bodies are complete SOAP 1.1
     * envelopes (raw-envelope mode): they are POSTed as-is to the service URL without `?WSDL`, with the full
     * SOAPAction URI from the WSDL binding (ASMX rejects a bare operation name).
     */
    private function seedCatastroSoap(ApiWorkspace $workspace): void
    {
        $service = $this->ensureService($workspace, 'catastro_soap', static function (ApiService $service): void {
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setName('Catastro — OVCCoordenadas (SOAP)');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setDescription(
                'Servicio SOAP de la Sede Electrónica del Catastro (Ministerio de Hacienda, España). '
                . 'Coordenadas de una referencia catastral (Consulta_CPMRC) y referencia catastral en unas coordenadas '
                . '(Consulta_RCCOOR). WSDL público sin autenticación para consultas no protegidas. '
                . 'Los cuerpos son sobres SOAP completos (modo sobre crudo).',
            );
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setBaseUrl('{{catastro_soap_wsdl}}');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setProtocol(ApiProtocol::Soap);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setAuthType(AuthType::None);
        });

        $this->ensureEndpoint($service, 'consulta_cpmrc', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('Consulta_CPMRC');
            $endpoint->setMethod(HttpMethod::Post);
            $endpoint->setPath('/');
            $endpoint->setSoapAction('http://tempuri.org/OVCServWeb/OVCCoordenadas/Consulta_CPMRC');
            $endpoint->setContentType('text/xml; charset=utf-8');
            $endpoint->setSortOrder(10);
            $endpoint->setRequestBodyTemplate(<<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <Provincia xmlns="http://www.catastro.meh.es/">MADRID</Provincia>
    <Municipio xmlns="http://www.catastro.meh.es/">MADRID</Municipio>
    <SRS xmlns="http://www.catastro.meh.es/">{{catastro_srs}}</SRS>
    <RefCat xmlns="http://www.catastro.meh.es/">1341701VK4714A</RefCat>
  </soap:Body>
</soap:Envelope>
XML);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'Coordinates of a cadastral reference (SOAP)',
                    'description' => 'Returns the coordinates (in SRS) and address of a 14-character cadastral reference. Example: Museo del Prado, Madrid.',
                    'notes'       => 'WSDL: ovc.catastro.meh.es OVCCoordenadas — operation Consulta_CPMRC. The body is a full SOAP envelope (raw-envelope mode).',
                ],
                'es' => [
                    'title'       => 'Coordenadas de una referencia catastral (SOAP)',
                    'description' => 'Devuelve las coordenadas (según SRS) y la dirección de una referencia catastral de 14 caracteres. Ejemplo: Museo del Prado, Madrid.',
                    'notes'       => 'Servicio público de consulta de datos catastrales no protegidos. El cuerpo es un sobre SOAP completo (modo sobre crudo).',
                ],
            ]);

            $this->addRequestExample($endpoint, 'Museo del Prado (WGS84)', $endpoint->getRequestBodyTemplate());

            $this->addResponseExample($endpoint, '200 OK — SOAP response', 200, <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <Consulta_Coordenadas xmlns="http://www.catastro.meh.es/">
      <consulta_coordenadas>
        <control><cucoor>1</cucoor><cuerr>0</cuerr></control>
        <coordenadas>
          <coord>
            <pc><pc1>1341701</pc1><pc2>VK4714A</pc2></pc>
            <geo><xcen>-3.69167131327452</xcen><ycen>40.4134609341573</ycen><srs>EPSG:4326</srs></geo>
            <ldt>PS PRADO 11 MADRID (MADRID)</ldt>
          </coord>
        </coordenadas>
      </consulta_coordenadas>
    </Consulta_Coordenadas>
  </soap:Body>
</soap:Envelope>
XML);

            $this->addResponseExample($endpoint, '500 — SOAP Fault (SOAPAction no reconocida)', 500, <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <soap:Fault>
      <faultcode>soap:Client</faultcode>
      <faultstring>Server did not recognize the value of HTTP Header SOAPAction: Consulta_CPMRC.</faultstring>
      <detail />
    </soap:Fault>
  </soap:Body>
</soap:Envelope>
XML);
        });

        $this->ensureEndpoint($service, 'consulta_rccoor', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('Consulta_RCCOOR');
            $endpoint->setMethod(HttpMethod::Post);
            $endpoint->setPath('/');
            $endpoint->setSoapAction('http://tempuri.org/OVCServWeb/OVCCoordenadas/Consulta_RCCOOR');
            $endpoint->setContentType('text/xml; charset=utf-8');
            $endpoint->setSortOrder(20);
            $endpoint->setRequestBodyTemplate(<<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <SRS xmlns="http://www.catastro.meh.es/">{{catastro_srs}}</SRS>
    <CoorX xmlns="http://www.catastro.meh.es/">-3.69214</CoorX>
    <CoorY xmlns="http://www.catastro.meh.es/">40.41378</CoorY>
  </soap:Body>
</soap:Envelope>
XML);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'Cadastral reference at coordinates (SOAP)',
                    'description' => 'Returns the cadastral parcel reference at a point (lon/lat in SRS). Example: Museo del Prado, Madrid.',
                    'notes'       => 'WSDL: ovc.catastro.meh.es OVCCoordenadas — operation Consulta_RCCOOR. The body is a full SOAP envelope (raw-envelope mode).',
                ],
                'es' => [
                    'title'       => 'Referencia catastral en unas coordenadas (SOAP)',
                    'description' => 'Devuelve la referencia catastral de la parcela en un punto (lon/lat según SRS). Ejemplo: Museo del Prado, Madrid.',
                    'notes'       => 'Servicio público de consulta de datos catastrales no protegidos. El cuerpo es un sobre SOAP completo (modo sobre crudo).',
                ],
            ]);

            $this->addRequestExample($endpoint, 'Museo del Prado (WGS84)', $endpoint->getRequestBodyTemplate());

            $this->addResponseExample($endpoint, '200 OK — SOAP response', 200, <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <Consulta_Coordenadas xmlns="http://www.catastro.meh.es/">
      <consulta_coordenadas>
        <control><cucoor>1</cucoor><cuerr>0</cuerr></control>
        <coordenadas>
          <coord>
            <pc><pc1>1341701</pc1><pc2>VK4714A</pc2></pc>
            <geo><xcen>-3.69214</xcen><ycen>40.41378</ycen><srs>EPSG:4326</srs></geo>
            <ldt>PS PRADO 11 MADRID (MADRID)</ldt>
          </coord>
        </coordenadas>
      </consulta_coordenadas>
    </Consulta_Coordenadas>
  </soap:Body>
</soap:Envelope>
XML);

            $this->addResponseExample($endpoint, '200 OK — sin referencia en esas coordenadas', 200, <<<'XML'
<consulta_coordenadas xmlns="http://www.catastro.meh.es/">
  <control><cucoor>0</cucoor><cuerr>1</cuerr></control>
  <lerr><err><cod>16</cod><des>PARA ESAS COORDENADAS NO HAY REFERENCIA DISPONIBLE</des></err></lerr>
</consulta_coordenadas>
XML);
        });

        $callejero = $this->ensureService($workspace, 'catastro_callejero_soap', static function (ApiService $service): void {
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setName('Catastro — OVCCallejero (SOAP)');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setDescription(
                'Servicio SOAP de callejero y datos descriptivos no protegidos de la Sede Electrónica del Catastro. '
                . 'Los cuerpos son sobres SOAP completos (modo sobre crudo).',
            );
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setBaseUrl('{{catastro_callejero_wsdl}}');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setProtocol(ApiProtocol::Soap);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setAuthType(AuthType::None);
        });

        $this->ensureEndpoint($callejero, 'consulta_dnprc', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('Consulta_DNPRC');
            $endpoint->setMethod(HttpMethod::Post);
            $endpoint->setPath('/');
            $endpoint->setSoapAction('http://tempuri.org/OVCServWeb/OVCCallejero/Consulta_DNPRC');
            $endpoint->setContentType('text/xml; charset=utf-8');
            $endpoint->setSortOrder(10);
            $endpoint->setRequestBodyTemplate(<<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <Provincia xmlns="http://www.catastro.meh.es/">MADRID</Provincia>
    <Municipio xmlns="http://www.catastro.meh.es/">MADRID</Municipio>
    <RefCat xmlns="http://www.catastro.meh.es/">1341701VK4714A</RefCat>
  </soap:Body>
</soap:Envelope>
XML);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'Descriptive cadastral data by reference (SOAP)',
                    'description' => 'Returns descriptive non-protected cadastral data for a 14/20-char reference (RC).',
                ],
                'es' => [
                    'title'       => 'Consulta descriptiva por referencia catastral (SOAP)',
                    'description' => 'Datos descriptivos no protegidos de una finca a partir de su referencia catastral (RC).',
                ],
            ]);

            $this->addRequestExample($endpoint, 'Museo del Prado (RC 14)', $endpoint->getRequestBodyTemplate());

            $this->addResponseExample($endpoint, '200 OK — datos descriptivos (extracto)', 200, <<<'XML'
<consulta_dnp xmlns="http://www.catastro.meh.es/">
  <control><cudnp>1</cudnp><cucons>6</cucons><cucul>0</cucul></control>
  <bico>
    <bi>
      <idbi><cn>UR</cn><rc><pc1>1341701</pc1><pc2>VK4714A</pc2><car>0001</car><cc1>A</cc1><cc2>I</cc2></rc></idbi>
      <ldt>PS PRADO 11 28014 MADRID (MADRID)</ldt>
      <debi><luso>Cultural</luso><sfc>30456</sfc><cpt>100,000000</cpt><ant>1999</ant></debi>
    </bi>
  </bico>
</consulta_dnp>
XML);
        });
    }

    private function seedCatastroRest(ApiWorkspace $workspace): void
    {
        $service = $this->ensureService($workspace, 'catastro_rest', static function (ApiService $service): void {
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setName('Catastro — Consulta REST (OVC)');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setDescription(
                'Endpoints HTTP de consulta catastral no protegida (documentación de referencia). '
                . 'Incluye consulta por RC y por coordenadas en formato XML/JSON según servicio.',
            );
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setBaseUrl('https://ovc.catastro.meh.es/ovcservweb/OVCSWLocalizacionRC');
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setProtocol(ApiProtocol::Rest);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setAuthType(AuthType::None);
            // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
            $service->setDefaultHeaders(['Accept' => 'application/xml']);
        });

        $this->ensureEndpoint($service, 'consulta_rc', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('Consulta por referencia catastral');
            $endpoint->setMethod(HttpMethod::Get);
            $endpoint->setPath('/Consulta_DNPRC');
            $endpoint->setContentType('application/xml');
            $endpoint->setQueryParams([
                'Provincia' => 'MADRID',
                'Municipio' => 'MADRID',
                'RC'        => '0076013DF2900010001',
            ]);
            $endpoint->setSortOrder(10);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'Cadastral reference lookup (HTTP)',
                    'description' => 'HTTP GET variant documented for cadastral descriptive queries by province, municipality and RC.',
                ],
                'es' => [
                    'title'       => 'Consulta por referencia catastral (HTTP)',
                    'description' => 'Variante HTTP GET para consulta descriptiva por provincia, municipio y RC.',
                    'notes'       => 'Administración pública — datos no protegidos.',
                ],
            ]);

            $this->addResponseExample($endpoint, '200 OK — XML', 200, <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<consulta_dnprc xmlns="http://www.catastro.meh.es/">
  <bico>
    <bi><idbi><cn>UR</cn><rc>0076013DF2900010001</rc></idbi></bi>
    <ldt>CL GRAN VIA 1 Madrid (Madrid)</ldt>
  </bico>
</consulta_dnprc>
XML);
        });

        $this->ensureEndpoint($service, 'consulta_coordenadas', function (ApiEndpoint $endpoint): void {
            $endpoint->setName('Consulta por coordenadas');
            $endpoint->setMethod(HttpMethod::Get);
            $endpoint->setPath('/OVCCoordenadas.asmx/Consulta_CPMRC');
            $endpoint->setContentType('application/xml');
            $endpoint->setQueryParams([
                'SRS'          => '{{catastro_srs}}',
                'Coordenada_X' => '-3.703790',
                'Coordenada_Y' => '40.416775',
            ]);
            $endpoint->setSortOrder(20);

            $this->addTranslations($endpoint, [
                'en' => [
                    'title'       => 'Lookup RC by coordinates (HTTP GET)',
                    'description' => 'Returns cadastral references for geographic coordinates. Same logic as SOAP Consulta_CPMRC.',
                ],
                'es' => [
                    'title'       => 'Consulta RC por coordenadas (HTTP GET)',
                    'description' => 'Obtiene referencias catastrales desde coordenadas geográficas.',
                ],
            ]);

            $this->addResponseExample($endpoint, '200 OK — XML coordenadas', 200, <<<'XML'
<?xml version="1.0"?>
<consulta_cpmrc>
  <coordenadas>
    <coord>
      <pc><pc1>0076013</pc1><pc2>DF29</pc2><pc3>0001</pc3><pc4>0001</pc4></pc>
      <geo><xcen>-3.70379</xcen><ycen>40.416775</ycen></geo>
    </coord>
  </coordenadas>
</consulta_cpmrc>
XML);
        });
    }

    private function ensureService(ApiWorkspace $workspace, string $slug, callable $configure): ApiService
    {
        $existing = $this->serviceRepository->findOneBy(['workspace' => $workspace, 'slug' => $slug]);
        if ($existing instanceof ApiService) {
            return $existing;
        }

        $service = new ApiService(ucfirst(str_replace('_', ' ', $slug)), $slug);
        $workspace->addService($service);
        $configure($service);
        $this->entityManager->persist($service);

        return $service;
    }

    /**
     * Existing endpoints are returned untouched; $configure (translations, examples) only runs on a new endpoint, so
     * the add* helpers below never meet an existing translation or example.
     *
     * @param callable(ApiEndpoint): void $configure
     */
    private function ensureEndpoint(ApiService $service, string $slug, callable $configure): ApiEndpoint
    {
        foreach ($service->getEndpoints() as $endpoint) {
            if ($endpoint->getSlug() === $slug) {
                return $endpoint;
            }
        }

        $endpoint = new ApiEndpoint(ucfirst(str_replace('_', ' ', $slug)), $slug);
        $service->addEndpoint($endpoint);
        $configure($endpoint);
        $this->entityManager->persist($endpoint);

        return $endpoint;
    }

    /**
     * @param array<string, array{title?: string, description?: string, notes?: string}> $locales
     */
    private function addTranslations(ApiEndpoint $endpoint, array $locales): void
    {
        foreach ($locales as $locale => $data) {
            $translation = new ApiEndpointTranslation($locale);
            $translation->setTitle($data['title'] ?? null);
            $translation->setDescription($data['description'] ?? null);
            $translation->setNotes($data['notes'] ?? null);
            $endpoint->addTranslation($translation);
        }
    }

    /** @param array<string, string> $headers */
    private function addRequestExample(
        ApiEndpoint $endpoint,
        string $name,
        ?string $body,
        array $headers = [],
    ): void {
        $example = new ApiRequestExample($name);
        $example->setRequestBody($body);
        if ($headers !== []) {
            $example->setHeaders($headers);
        }

        $endpoint->addRequestExample($example);
    }

    private function addResponseExample(
        ApiEndpoint $endpoint,
        string $name,
        int $statusCode,
        string $body,
    ): void {
        $example = new ApiResponseExample($name, $statusCode);
        $example->setResponseBody($body);
        $endpoint->addResponseExample($example);
    }
}
