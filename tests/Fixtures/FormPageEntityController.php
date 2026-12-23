<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Fixtures;

use CrisperCode\Attribute\EntityControllerAttribute;
use CrisperCode\Controller\EntityController\FormPageEntityControllerBase;
use CrisperCode\Entity\EntityInterface;
use CrisperCode\EntityManager\EntityManagerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Form controller whose hook asks for the page entity, which form() itself does not.
 */
#[EntityControllerAttribute(entityManagerClass: EntityManagerInterface::class, pageTemplate: 'entity.twig')]
class FormPageEntityController extends FormPageEntityControllerBase
{
    public function getPageTitle(?EntityInterface $entity): string
    {
        return 'Form';
    }

    public function submit(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $response;
    }

    protected function getDeleteRedirectUrl(?string $entity_id): string
    {
        return '/';
    }

    protected function getFormAction(?EntityInterface $entity): string
    {
        return '/';
    }

    protected function getAdditionalVariables(ServerRequestInterface $request): array
    {
        return ['hook_entity' => $this->getPageEntity($request)];
    }
}
