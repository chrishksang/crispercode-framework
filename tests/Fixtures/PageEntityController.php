<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Fixtures;

use CrisperCode\Attribute\EntityControllerAttribute;
use CrisperCode\Controller\EntityController\PageEntityControllerBase;
use CrisperCode\Entity\EntityInterface;
use CrisperCode\EntityManager\EntityManagerInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Page controller whose hook asks for the page entity again, as apps' controllers do.
 */
#[EntityControllerAttribute(entityManagerClass: EntityManagerInterface::class, pageTemplate: 'entity.twig')]
class PageEntityController extends PageEntityControllerBase
{
    public function getPageTitle(?EntityInterface $entity): string
    {
        return 'Page';
    }

    protected function getAdditionalVariables(ServerRequestInterface $request): array
    {
        return ['hook_entity' => $this->getPageEntity($request)];
    }
}
