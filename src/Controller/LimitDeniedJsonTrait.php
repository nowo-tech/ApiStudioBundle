<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Controller;

use Nowo\ApiStudioBundle\Event\ApiStudioLimitDeniedException;
use Nowo\ApiStudioBundle\Ui\ApiStudioPages;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The JSON answer of a run refused by ApiRequestRunCheckEvent (1.26.0, AS-LIMITS-1): 403 `{error, code}`, `error` the
 * bundle's message in the request locale (English without the optional `translator` of the controller's locator),
 * `code` the listener's reason code.
 */
trait LimitDeniedJsonTrait
{
    private function limitDeniedJson(ApiStudioLimitDeniedException $denied): JsonResponse
    {
        $message    = $denied->getMessage();
        $translator = $this->container->has('translator') ? $this->container->get('translator') : null;
        if ($translator instanceof TranslatorInterface) {
            $message = $translator->trans($denied->messageKey(), [], ApiStudioPages::DOMAIN);
        }

        return new JsonResponse(['error' => $message, 'code' => $denied->reason], Response::HTTP_FORBIDDEN);
    }
}
