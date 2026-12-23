<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Doctrine\ORM\EntityManagerInterface;
use Ibexa\Contracts\AdminUi\Notification\TranslatableNotificationHandlerInterface;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Values\User\UserReference;
use Novactive\Bundle\eZSEOBundle\Controller\Admin\BulkEditController;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\History\StalledRequestDetector;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestAccessChecker;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestCreator;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestDecider;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestPager;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\ErrorFileGenerator;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\ExampleFileGenerator;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\InvalidRequestFileException;
use Novactive\Bundle\eZSEOBundle\Core\Helper\SpreadsheetHelper;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\ApplyBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\PruneBulkEditRequests;
use Novactive\Bundle\eZSEOBundle\Tests\Support\BulkEditSettingsTrait;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * @SuppressWarnings(PHPMD.TooManyMethods)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
#[AllowMockObjectsWithoutExpectations]
class BulkEditControllerTest extends TestCase
{
    use BulkEditSettingsTrait;

    private const USER_ID = 14;

    /** @var array<string, bool> */
    private array $policies = ['create' => true, 'view_all' => false];

    private MockObject&EntityManagerInterface $entityManager;
    private MockObject&RequestCreator $creator;
    private MockObject&MessageBusInterface $bus;
    private MockObject&CsrfTokenManagerInterface $csrf;
    private MockObject&FormFactoryInterface $formFactory;
    private MockObject&Environment $twig;
    private MockObject&ExampleFileGenerator $example;
    private MockObject&ErrorFileGenerator $errorFile;
    private BulkEditController $controller;

    /** @var list<array{string, string, ?string}> */
    private array $notifications = [];

    /** @var array<string, mixed> */
    private array $rendered = [];

    protected function setUp(): void
    {
        $this->policies = ['create' => true, 'view_all' => false];
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->creator = $this->createMock(RequestCreator::class);
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $this->formFactory = $this->createMock(FormFactoryInterface::class);
        $this->twig = $this->createMock(Environment::class);
        $this->example = $this->createMock(ExampleFileGenerator::class);
        $this->errorFile = $this->createMock(ErrorFileGenerator::class);
        $this->notifications = [];

        $permissions = $this->createMock(PermissionResolver::class);
        $permissions->method('hasAccess')->willReturnCallback(
            fn (string $module, string $function) => 'novaseobundle.bulk_edit' === $module &&
                ($this->policies[$function] ?? false)
        );
        $permissions->method('getCurrentUserReference')->willReturn(
            $this->createConfiguredMock(UserReference::class, ['getUserId' => self::USER_ID])
        );

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $key, array $params = []) => $key.($params ? ' '.json_encode($params) : '')
        );

        $this->twig->method('render')->willReturnCallback(
            function (string $template, array $params): string {
                $this->rendered = ['template' => $template] + $params;

                return 'html';
            }
        );

        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $name, array $params = []) => '/'.$name.($params ? '?'.http_build_query($params) : '')
        );
        $requestStack = new RequestStack();
        $requestStack->push(new Request());

        $notificationHandler = $this->createMock(TranslatableNotificationHandlerInterface::class);
        foreach (['success', 'warning', 'error'] as $type) {
            $notificationHandler->method($type)->willReturnCallback(
                function (string $message, array $params = [], ?string $domain = null) use ($type): void {
                    $this->notifications[] = [$type, $message, $domain];
                }
            );
        }

        $pager = $this->createMock(RequestPager::class);
        $pager->method('getRequests')->willReturnCallback(static fn () => new Pagerfanta(new ArrayAdapter([])));
        $pager->method('getRows')->willReturnCallback(static fn () => new Pagerfanta(new ArrayAdapter([])));

        $this->controller = new BulkEditController(
            $this->entityManager,
            new RequestAccessChecker($permissions),
            $this->creator,
            new RequestDecider($this->entityManager, new RequestStateMachine(), $this->bus),
            $pager,
            new RequestStateMachine(),
            new StalledRequestDetector($this->settings()),
            $this->example,
            $this->errorFile,
            $translator,
            $notificationHandler,
        );
        $this->controller->setContainer($this->buildContainer($router, $requestStack));
    }

    public function testListIsForbiddenWithoutAnyPolicy(): void
    {
        $this->policies = ['create' => false, 'view_all' => false];
        $this->expectException(AccessDeniedException::class);
        $this->controller->listAction(new Request());
    }

    public function testListWithViewAllOnlyHasNoFormAndShowsAuthors(): void
    {
        $this->policies = ['create' => false, 'view_all' => true];
        $response = $this->controller->listAction(new Request());

        self::assertSame(200, $response->getStatusCode());
        self::assertNull($this->rendered['form']);
        self::assertTrue($this->rendered['show_authors']);
        self::assertTrue($this->rendered['is_expanded'], 'no request yet: expanded');
        self::assertSame([], $this->rendered['stalled_ids']);
    }

    public function testListWithCreatePolicyRendersForm(): void
    {
        $form = $this->expectForm();
        $form->method('isSubmitted')->willReturn(false);
        $this->controller->listAction(new Request());

        self::assertInstanceOf(FormView::class, $this->rendered['form']);
        self::assertFalse($this->rendered['show_authors']);
        self::assertSame('@NovaeZSEO/platform_admin/bulk_edit/list.html.twig', $this->rendered['template']);
    }

    public function testUploadIsForbiddenWithoutCreatePolicy(): void
    {
        $this->policies = ['create' => false, 'view_all' => true];
        $this->creator->expects(self::never())->method('__invoke');
        $this->expectException(AccessDeniedException::class);
        $this->controller->listAction($this->post());
    }

    public function testUploadRedirectsToTheNewRequest(): void
    {
        $path = $this->temporaryFile();
        $bulk = $this->bulkRequest(7, self::USER_ID, BulkEditRequest::STATUS_PENDING_ANALYSIS);
        $this->creator->expects(self::once())->method('__invoke')
            ->with($path, 'seo.xlsx', self::USER_ID)->willReturn($bulk);
        $this->expectForm(true, true, ['file' => new UploadedFile($path, 'seo.xlsx', null, null, true)]);

        $response = $this->controller->listAction($this->post());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/novaseo_bulk_edit_show?id=7', $response->headers->get('Location'));
        self::assertSame([['success', 'bulk_edit.flash.created', 'bulk_edit']], $this->notifications);
        unlink($path);
    }

    public function testRejectedFileShowsItsReasonOnTheForm(): void
    {
        $path = $this->temporaryFile();
        $this->creator->method('__invoke')->willThrowException(
            new InvalidRequestFileException('bulk_edit.error.too_many_rows', ['%max%' => 10])
        );
        $form = $this->expectForm(true, true, ['file' => new UploadedFile($path, 'seo.xlsx', null, null, true)]);
        $fileField = $this->createMock(FormInterface::class);
        $fileField->expects(self::once())->method('addError')->with(
            self::callback(
                static fn (FormError $error) => 'bulk_edit.error.too_many_rows {"%max%":10}' === $error->getMessage()
            )
        );
        $form->method('get')->with('file')->willReturn($fileField);

        $response = $this->controller->listAction($this->post());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('@NovaeZSEO/platform_admin/bulk_edit/list.html.twig', $this->rendered['template']);
        unlink($path);
    }

    public function testInvalidFormExpandsTheUploadSection(): void
    {
        $this->expectForm(true, false);
        $this->creator->expects(self::never())->method('__invoke');

        $this->controller->listAction($this->post());

        self::assertTrue($this->rendered['is_expanded']);
    }

    public function testShowIsForbiddenForForeignRequestWithoutViewAll(): void
    {
        $this->entityManager->method('find')->willReturn($this->bulkRequest(3, 99, 'completed'));
        $this->expectException(AccessDeniedException::class);
        $this->controller->showAction(new Request(), 3);
    }

    public function testShowIsAllowedForViewAllButCannotConfirm(): void
    {
        $this->policies = ['create' => false, 'view_all' => true];
        $this->entityManager->method('find')->willReturn(
            $this->bulkRequest(3, 99, BulkEditRequest::STATUS_AWAITING_CONFIRMATION)
        );
        $this->controller->showAction(new Request(['status' => 'bogus']), 3);

        self::assertFalse($this->rendered['can_confirm']);
        self::assertFalse($this->rendered['can_cancel']);
        self::assertNull($this->rendered['status_filter'], 'unknown status filter ignored');
    }

    public function testShowOwnerAwaitingConfirmationMayDecide(): void
    {
        $bulk = $this->bulkRequest(3, self::USER_ID, BulkEditRequest::STATUS_AWAITING_CONFIRMATION);
        $bulk->setMatchedRows(2);
        $this->entityManager->method('find')->willReturn($bulk);
        $this->controller->showAction(new Request(['status' => 'matched']), 3);

        self::assertTrue($this->rendered['can_confirm']);
        self::assertTrue($this->rendered['can_cancel']);
        self::assertSame('matched', $this->rendered['status_filter']);
        self::assertFalse($this->rendered['stalled']);
    }

    public function testShowHidesConfirmWhenNoRowMatched(): void
    {
        $this->entityManager->method('find')->willReturn(
            $this->bulkRequest(3, self::USER_ID, BulkEditRequest::STATUS_AWAITING_CONFIRMATION)
        );
        $this->controller->showAction(new Request(), 3);

        self::assertFalse($this->rendered['can_confirm']);
        self::assertTrue($this->rendered['can_cancel'], 'a request with nothing to apply can still be cancelled');
    }

    public function testShowUnknownRequestIs404(): void
    {
        $this->entityManager->method('find')->willReturn(null);
        $this->expectException(NotFoundHttpException::class);
        $this->controller->showAction(new Request(), 3);
    }

    public function testConfirmQueuesAndDispatchesApply(): void
    {
        $bulk = $this->bulkRequest(5, self::USER_ID, BulkEditRequest::STATUS_AWAITING_CONFIRMATION);
        $this->entityManager->method('find')->willReturn($bulk);
        $this->csrf->method('isTokenValid')->willReturnCallback(
            static fn (CsrfToken $token) => 'novaseo_bulk_edit_confirm_5' === $token->getId()
        );
        $this->entityManager->expects(self::once())->method('flush');
        $this->bus->expects(self::once())->method('dispatch')->with(
            self::callback(static fn ($m) => $m instanceof ApplyBulkEditRequest && 5 === $m->getRequestId())
        )->willReturn(new Envelope(new stdClass()));

        $response = $this->controller->confirmAction(new Request([], ['_token' => 't']), 5);

        self::assertSame(BulkEditRequest::STATUS_QUEUED, $bulk->getStatus());
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/novaseo_bulk_edit_show?id=5', $response->headers->get('Location'));
        self::assertSame([['success', 'bulk_edit.flash.confirmed', 'bulk_edit']], $this->notifications);
    }

    public function testConfirmWithInvalidCsrfIsRefused(): void
    {
        $bulk = $this->bulkRequest(5, self::USER_ID, BulkEditRequest::STATUS_AWAITING_CONFIRMATION);
        $this->entityManager->method('find')->willReturn($bulk);
        $this->csrf->method('isTokenValid')->willReturn(false);
        $this->bus->expects(self::never())->method('dispatch');

        try {
            $this->controller->confirmAction(new Request([], ['_token' => 'bad']), 5);
            self::fail('Expected AccessDeniedException');
        } catch (AccessDeniedException) {
            self::assertSame(BulkEditRequest::STATUS_AWAITING_CONFIRMATION, $bulk->getStatus());
        }
    }

    public function testConfirmWithoutTokenIsRefused(): void
    {
        $this->entityManager->method('find')->willReturn(
            $this->bulkRequest(5, self::USER_ID, BulkEditRequest::STATUS_AWAITING_CONFIRMATION)
        );
        $this->expectException(AccessDeniedException::class);
        $this->controller->confirmAction(new Request(), 5);
    }

    public function testConfirmRefusedWhenAuthorLostCreatePolicy(): void
    {
        $this->policies = ['create' => false, 'view_all' => true];
        $bulk = $this->bulkRequest(5, self::USER_ID, BulkEditRequest::STATUS_AWAITING_CONFIRMATION);
        $this->entityManager->method('find')->willReturn($bulk);
        $this->csrf->method('isTokenValid')->willReturn(true);
        $this->bus->expects(self::never())->method('dispatch');
        $this->entityManager->expects(self::never())->method('flush');

        $response = $this->controller->confirmAction(new Request([], ['_token' => 't']), 5);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(BulkEditRequest::STATUS_AWAITING_CONFIRMATION, $bulk->getStatus());
        self::assertSame([['warning', 'bulk_edit.flash.author_cannot_confirm', 'bulk_edit']], $this->notifications);
    }

    public function testConfirmWithoutCreatePolicyStillChecksCsrf(): void
    {
        $this->policies = ['create' => false, 'view_all' => false];
        $this->entityManager->method('find')->willReturn(
            $this->bulkRequest(5, self::USER_ID, BulkEditRequest::STATUS_AWAITING_CONFIRMATION)
        );
        $this->csrf->method('isTokenValid')->willReturn(false);
        $this->expectException(AccessDeniedException::class);
        $this->controller->confirmAction(new Request([], ['_token' => 'bad']), 5);
    }

    public function testCancelIsForbiddenWithoutCreatePolicy(): void
    {
        $this->policies = ['create' => false, 'view_all' => true];
        $this->entityManager->method('find')->willReturn(
            $this->bulkRequest(5, self::USER_ID, BulkEditRequest::STATUS_AWAITING_CONFIRMATION)
        );
        $this->expectException(AccessDeniedException::class);
        $this->controller->cancelAction(new Request([], ['_token' => 't']), 5);
    }

    public function testConfirmAndCancelUnknownRequestIs404(): void
    {
        $this->entityManager->method('find')->willReturn(null);
        $this->expectException(NotFoundHttpException::class);
        $this->controller->cancelAction(new Request([], ['_token' => 't']), 5);
    }

    public function testSampleStreamsXlsxWithCreatePolicy(): void
    {
        $this->example->method('generate')->willReturn('xlsx-bytes');
        $response = $this->controller->sampleAction();

        self::assertSame('xlsx-bytes', $response->getContent());
        self::assertSame(SpreadsheetHelper::CONTENT_TYPE, $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
    }

    public function testSampleAllowedWithViewAllOnlyAndForbiddenWithoutPolicy(): void
    {
        $this->example->method('generate')->willReturn('x');
        $this->policies = ['create' => false, 'view_all' => true];
        self::assertSame(200, $this->controller->sampleAction()->getStatusCode());

        $this->policies = ['create' => false, 'view_all' => false];
        $this->expectException(AccessDeniedException::class);
        $this->controller->sampleAction();
    }

    public function testErrorsStreamsXlsxForOwner(): void
    {
        $bulk = $this->bulkRequest(8, self::USER_ID, BulkEditRequest::STATUS_PARTIALLY_FAILED);
        $this->entityManager->method('find')->willReturn($bulk);
        $this->errorFile->expects(self::once())->method('__invoke')->with($bulk)->willReturn('err-bytes');

        $response = $this->controller->errorsAction(8);

        self::assertSame('err-bytes', $response->getContent());
        self::assertSame(SpreadsheetHelper::CONTENT_TYPE, $response->headers->get('Content-Type'));
        self::assertStringContainsString('errors.xlsx', (string) $response->headers->get('Content-Disposition'));
    }

    public function testErrorsAllowedForViewAllAndForbiddenForForeignRequest(): void
    {
        $this->entityManager->method('find')->willReturn($this->bulkRequest(8, 99, 'completed'));
        $this->errorFile->method('__invoke')->willReturn('x');
        $this->policies = ['create' => true, 'view_all' => true];
        self::assertSame(200, $this->controller->errorsAction(8)->getStatusCode());

        $this->policies = ['create' => true, 'view_all' => false];
        $this->expectException(AccessDeniedException::class);
        $this->controller->errorsAction(8);
    }

    public function testErrorsUnknownRequestIs404(): void
    {
        $this->entityManager->method('find')->willReturn(null);
        $this->expectException(NotFoundHttpException::class);
        $this->controller->errorsAction(8);
    }

    public function testListDoesNotPassAuthorNames(): void
    {
        $this->policies = ['create' => false, 'view_all' => true];
        $this->controller->listAction(new Request());

        self::assertArrayNotHasKey('author_names', $this->rendered);
    }

    public function testConfirmRefusedForNonOwner(): void
    {
        $this->entityManager->method('find')->willReturn(
            $this->bulkRequest(5, 99, BulkEditRequest::STATUS_AWAITING_CONFIRMATION)
        );
        $this->expectException(AccessDeniedException::class);
        $this->controller->confirmAction(new Request([], ['_token' => 't']), 5);
    }

    public function testConfirmInWrongStateOnlyWarns(): void
    {
        $bulk = $this->bulkRequest(5, self::USER_ID, BulkEditRequest::STATUS_COMPLETED);
        $this->entityManager->method('find')->willReturn($bulk);
        $this->csrf->method('isTokenValid')->willReturn(true);
        $this->entityManager->expects(self::never())->method('flush');
        $this->bus->expects(self::never())->method('dispatch');

        $this->controller->confirmAction(new Request([], ['_token' => 't']), 5);

        self::assertSame([['warning', 'bulk_edit.flash.cannot_confirm', 'bulk_edit']], $this->notifications);
    }

    public function testCancelCancelsAndDispatchesPrune(): void
    {
        $bulk = $this->bulkRequest(5, self::USER_ID, BulkEditRequest::STATUS_AWAITING_CONFIRMATION);
        $this->entityManager->method('find')->willReturn($bulk);
        $this->csrf->method('isTokenValid')->willReturn(true);
        $this->entityManager->expects(self::once())->method('flush');
        $this->bus->expects(self::once())->method('dispatch')->with(
            self::isInstanceOf(PruneBulkEditRequests::class)
        )->willReturn(new Envelope(new stdClass()));

        $response = $this->controller->cancelAction(new Request([], ['_token' => 't']), 5);

        self::assertSame(BulkEditRequest::STATUS_CANCELLED, $bulk->getStatus());
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/novaseo_bulk_edit_list', $response->headers->get('Location'));
        self::assertSame([['success', 'bulk_edit.flash.cancelled', 'bulk_edit']], $this->notifications);
    }

    public function testCancelInWrongStateOnlyWarns(): void
    {
        $bulk = $this->bulkRequest(5, self::USER_ID, BulkEditRequest::STATUS_COMPLETED);
        $this->entityManager->method('find')->willReturn($bulk);
        $this->csrf->method('isTokenValid')->willReturn(true);
        $this->bus->expects(self::never())->method('dispatch');

        $response = $this->controller->cancelAction(new Request([], ['_token' => 't']), 5);

        self::assertSame('/novaseo_bulk_edit_show?id=5', $response->headers->get('Location'));
        self::assertSame([['warning', 'bulk_edit.flash.cannot_cancel', 'bulk_edit']], $this->notifications);
    }

    public function testCancelWithInvalidCsrfIsRefused(): void
    {
        $this->entityManager->method('find')->willReturn(
            $this->bulkRequest(5, self::USER_ID, BulkEditRequest::STATUS_AWAITING_CONFIRMATION)
        );
        $this->csrf->method('isTokenValid')->willReturn(false);
        $this->expectException(AccessDeniedException::class);
        $this->controller->cancelAction(new Request([], ['_token' => 'bad']), 5);
    }

    private function buildContainer(RouterInterface $router, RequestStack $requestStack): Container
    {
        $container = new Container();
        $container->set('router', $router);
        $container->set('twig', $this->twig);
        $container->set('form.factory', $this->formFactory);
        $container->set('request_stack', $requestStack);
        $container->set('security.csrf.token_manager', $this->csrf);

        return $container;
    }

    /**
     * @param array<string, mixed>|null $data
     *
     * @return MockObject&FormInterface
     */
    private function expectForm(bool $submitted = false, bool $valid = true, ?array $data = null): MockObject
    {
        $form = $this->createMock(FormInterface::class);
        $form->method('handleRequest')->willReturnSelf();
        $form->method('isSubmitted')->willReturn($submitted);
        $form->method('isValid')->willReturnCallback(static fn () => $valid);
        $form->method('getData')->willReturn($data);
        $form->method('createView')->willReturn(new FormView());
        $this->formFactory->method('create')->willReturn($form);

        return $form;
    }

    private function post(): Request
    {
        return Request::create('/', Request::METHOD_POST);
    }

    private function temporaryFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'novaseo');
        file_put_contents($path, 'x');

        return $path;
    }

    private function bulkRequest(int $id, int $authorId, string $status): BulkEditRequest
    {
        $request = new BulkEditRequest($authorId, 'seo.xlsx');
        $request->setStatus($status);
        $property = new ReflectionProperty(BulkEditRequest::class, 'id');
        $property->setAccessible(true);
        $property->setValue($request, $id);

        return $request;
    }
}
