<?php

declare(strict_types=1);

namespace Tests\CrisperCode\Controller\EntityController;

use CrisperCode\EntityManager\EntityManagerInterface;
use CrisperCode\Service\FlashMessageService;
use DI\Container;
use MeekroDB;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\CrisperCode\Fixtures\FormPageEntityController;
use Tests\CrisperCode\Fixtures\PageEntityController;
use Tests\CrisperCode\Fixtures\TestUser;
use Twig\Loader\ArrayLoader;

/**
 * One controller instance serving several requests, as under a long-running
 * worker: the entity it memoises must not outlive the request it was loaded for.
 */
class PageEntityMemoTest extends TestCase
{
    private Container $container;

    private Twig $view;

    /** @var list<int> IDs passed to the entity manager's load(), in order. */
    private array $loadedIds = [];

    protected function setUp(): void
    {
        $entities = [];
        foreach ([9, 23] as $id) {
            $entities[$id] = new TestUser($this->createStub(MeekroDB::class));
            $entities[$id]->id = $id;
        }

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('load')->willReturnCallback(function (int $id) use ($entities): ?TestUser {
            $this->loadedIds[] = $id;
            return $entities[$id] ?? null;
        });

        $this->container = new Container([
            EntityManagerInterface::class => $entityManager,
            FlashMessageService::class => $this->createStub(FlashMessageService::class),
        ]);
        $this->view = new Twig(new ArrayLoader([
            'entity.twig' => 'entity {{ entity.id }}, hook {{ hook_entity.id }}',
        ]));
    }

    public function testSecondPageRequestRendersItsOwnEntity(): void
    {
        $controller = new PageEntityController($this->container, $this->view);

        $first = $controller->page($this->requestFor('9'), new Response());
        $second = $controller->page($this->requestFor('23'), new Response());

        self::assertSame('entity 9, hook 9', (string) $first->getBody());
        self::assertSame('entity 23, hook 23', (string) $second->getBody());
        self::assertSame([9, 23], $this->loadedIds);
    }

    public function testHookReusesTheEntityLoadedByPage(): void
    {
        $controller = new PageEntityController($this->container, $this->view);

        $response = $controller->page($this->requestFor('9'), new Response());

        self::assertSame('entity 9, hook 9', (string) $response->getBody());
        self::assertSame([9], $this->loadedIds);
    }

    public function testPageForAMissingEntityIsNotFoundAfterAnEarlierRequest(): void
    {
        $controller = new PageEntityController($this->container, $this->view);

        $controller->page($this->requestFor('9'), new Response());
        $response = $controller->page($this->requestFor('404'), new Response());

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame([9, 404], $this->loadedIds);
    }

    public function testHookInSecondFormRequestGetsItsOwnEntity(): void
    {
        $controller = new FormPageEntityController($this->container, $this->view);

        $first = $controller->form($this->requestFor('9'), new Response());
        $second = $controller->form($this->requestFor('23'), new Response());

        self::assertSame('entity 9, hook 9', (string) $first->getBody());
        self::assertSame('entity 23, hook 23', (string) $second->getBody());
        // Twice each: form() loads the entity itself, without the memo.
        self::assertSame([9, 9, 23, 23], $this->loadedIds);
    }

    private function requestFor(string $id): ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest('GET', '/items/' . $id)
            ->withAttribute('id', $id);
    }
}
