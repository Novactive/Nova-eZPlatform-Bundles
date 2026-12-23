<?php

/**
 * NovaeZSEOBundle BulkEditController.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Ibexa\Contracts\AdminUi\Controller\Controller;
use Ibexa\Contracts\AdminUi\Notification\TranslatableNotificationHandlerInterface;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\History\StalledRequestDetector;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestAccessChecker;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestCreator;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestDecider;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestPager;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\ErrorFileGenerator;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\ExampleFileGenerator;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\InvalidRequestFileException;
use Novactive\Bundle\eZSEOBundle\Core\Helper\SpreadsheetHelper;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Novactive\Bundle\eZSEOBundle\Form\Type\BulkEditUploadType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Back-office pages of the bulk metadata edit.
 *
 * The routes are imported by BulkEditRouteLoader, which adds the "/novaseo/bulk-edit" prefix: no class-level @Route.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class BulkEditController extends Controller
{
    public const ROUTE_LIST = 'novaseo_bulk_edit_list';
    public const ROUTE_SHOW = 'novaseo_bulk_edit_show';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestAccessChecker $accessChecker,
        private readonly RequestCreator $requestCreator,
        private readonly RequestDecider $decider,
        private readonly RequestPager $pager,
        private readonly RequestStateMachine $stateMachine,
        private readonly StalledRequestDetector $stalledDetector,
        private readonly ExampleFileGenerator $exampleFileGenerator,
        private readonly ErrorFileGenerator $errorFileGenerator,
        private readonly TranslatorInterface $translator,
        private readonly TranslatableNotificationHandlerInterface $notificationHandler
    ) {
    }

    /**
     * Upload form (create policy) above the requests history (all requests with the view_all policy, else the
     * user's own).
     *
     * @Route("/", name=BulkEditController::ROUTE_LIST, methods={"GET", "POST"})
     */
    public function listAction(Request $request): Response
    {
        if ($request->isMethod(Request::METHOD_POST)) {
            $this->accessChecker->assertCanCreate();
        } else {
            $this->accessChecker->assertCanAccessModule();
        }

        $form = null;
        if ($this->accessChecker->canCreate()) {
            $form = $this->createForm(BulkEditUploadType::class);
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                $bulkRequest = $this->createBulkRequest($form);
                if (null !== $bulkRequest) {
                    $this->notificationHandler->success(
                        'bulk_edit.flash.created',
                        [],
                        RowReason::TRANSLATION_DOMAIN
                    );

                    return $this->redirectToRoute(self::ROUTE_SHOW, ['id' => $bulkRequest->getId()]);
                }
            }
        }

        $canViewAll = $this->accessChecker->canViewAll();
        $pager = $this->pager->getRequests(
            $canViewAll ? null : $this->accessChecker->getCurrentUserId(),
            $this->getPage($request)
        );
        $hasErrors = null !== $form && $form->isSubmitted() && !$form->isValid();

        return $this->render('@NovaeZSEO/platform_admin/bulk_edit/list.html.twig', [
            'form' => $form?->createView(),
            'pager' => $pager,
            'is_expanded' => $hasErrors || 0 === $pager->getNbResults(),
            'show_authors' => $canViewAll,
            'stalled_ids' => $this->stalledDetector->stalledIds($pager->getCurrentPageResults()),
        ]);
    }

    /**
     * @Route("/sample.xlsx", name="novaseo_bulk_edit_sample", methods={"GET"})
     */
    public function sampleAction(): Response
    {
        $this->accessChecker->assertCanAccessModule();

        return $this->download($this->exampleFileGenerator->generate(), 'seo-bulk-edit-example.xlsx');
    }

    /**
     * @Route("/{id}/errors.xlsx", name="novaseo_bulk_edit_errors", requirements={"id"="\d+"}, methods={"GET"})
     */
    public function errorsAction(int $id): Response
    {
        $bulkRequest = $this->load($id);
        $this->accessChecker->assertCanView($bulkRequest);

        return $this->download(
            ($this->errorFileGenerator)($bulkRequest),
            sprintf('seo-bulk-edit-%d-errors.xlsx', $id)
        );
    }

    /**
     * One request with its rows, optionally filtered by row status ("status" query parameter). Only its author,
     * still holding the create policy, may confirm or cancel it; a request without any matched row has nothing to
     * apply and cannot be confirmed.
     *
     * @Route("/{id}", name=BulkEditController::ROUTE_SHOW, requirements={"id"="\d+"}, methods={"GET"})
     */
    public function showAction(Request $request, int $id): Response
    {
        $bulkRequest = $this->load($id);
        $this->accessChecker->assertCanView($bulkRequest);

        $statusFilter = $request->query->get('status');
        $statusFilter = \is_string($statusFilter) && \in_array($statusFilter, BulkEditRow::STATUSES, true)
            ? $statusFilter
            : null;
        $canWrite = $this->accessChecker->isOwner($bulkRequest) && $this->accessChecker->canCreate();

        return $this->render('@NovaeZSEO/platform_admin/bulk_edit/show.html.twig', [
            'request' => $bulkRequest,
            'rows_pager' => $this->pager->getRows($bulkRequest, $statusFilter, $this->getPage($request)),
            'status_filter' => $statusFilter,
            'can_confirm' => $canWrite && $bulkRequest->getMatchedRows() > 0 &&
                $this->stateMachine->canTransition($bulkRequest, BulkEditRequest::STATUS_QUEUED),
            'can_cancel' => $canWrite &&
                $this->stateMachine->canTransition($bulkRequest, BulkEditRequest::STATUS_CANCELLED),
            'stalled' => $this->stalledDetector->isStalled($bulkRequest),
            'row_statuses' => BulkEditRow::STATUSES,
        ]);
    }

    /**
     * @Route("/{id}/confirm", name="novaseo_bulk_edit_confirm", requirements={"id"="\d+"}, methods={"POST"})
     */
    public function confirmAction(Request $request, int $id): Response
    {
        $bulkRequest = $this->load($id);
        $this->accessChecker->assertCanDecide($bulkRequest, false);
        $this->assertCsrfToken($request, 'novaseo_bulk_edit_confirm_'.$id);

        // the author may have lost the create policy since the upload
        if (!$this->accessChecker->canCreate()) {
            $this->notificationHandler->warning(
                'bulk_edit.flash.author_cannot_confirm',
                [],
                RowReason::TRANSLATION_DOMAIN
            );
        } elseif ($this->decider->confirm($bulkRequest)) {
            $this->notificationHandler->success('bulk_edit.flash.confirmed', [], RowReason::TRANSLATION_DOMAIN);
        } else {
            $this->notificationHandler->warning('bulk_edit.flash.cannot_confirm', [], RowReason::TRANSLATION_DOMAIN);
        }

        return $this->redirectToRoute(self::ROUTE_SHOW, ['id' => $id]);
    }

    /**
     * @Route("/{id}/cancel", name="novaseo_bulk_edit_cancel", requirements={"id"="\d+"}, methods={"POST"})
     */
    public function cancelAction(Request $request, int $id): Response
    {
        $bulkRequest = $this->load($id);
        $this->accessChecker->assertCanDecide($bulkRequest, true);
        $this->assertCsrfToken($request, 'novaseo_bulk_edit_cancel_'.$id);

        if (!$this->decider->cancel($bulkRequest)) {
            $this->notificationHandler->warning('bulk_edit.flash.cannot_cancel', [], RowReason::TRANSLATION_DOMAIN);

            return $this->redirectToRoute(self::ROUTE_SHOW, ['id' => $id]);
        }
        $this->notificationHandler->success('bulk_edit.flash.cancelled', [], RowReason::TRANSLATION_DOMAIN);

        return $this->redirectToRoute(self::ROUTE_LIST);
    }

    /**
     * Creates the request from the uploaded file (removed by PHP at the end of the HTTP request). Null when the file
     * is rejected, the reason being added to the form errors.
     */
    private function createBulkRequest(FormInterface $form): ?BulkEditRequest
    {
        $file = $form->getData()['file'];
        try {
            return ($this->requestCreator)(
                $file->getPathname(),
                $file->getClientOriginalName(),
                $this->accessChecker->getCurrentUserId()
            );
        } catch (InvalidRequestFileException $exception) {
            $message = $this->translator->trans(
                $exception->getTranslationKey(),
                $exception->getTranslationParameters(),
                RowReason::TRANSLATION_DOMAIN
            );
            $form->get('file')->addError(new FormError($message));

            return null;
        }
    }

    private function load(int $id): BulkEditRequest
    {
        $bulkRequest = $this->entityManager->find(BulkEditRequest::class, $id);
        if (!$bulkRequest instanceof BulkEditRequest) {
            throw $this->createNotFoundException(sprintf('Bulk edit request #%d not found.', $id));
        }

        return $bulkRequest;
    }

    private function assertCsrfToken(Request $request, string $tokenId): void
    {
        $token = $request->request->get('_token');
        if (!\is_string($token) || !$this->isCsrfTokenValid($tokenId, $token)) {
            throw new AccessDeniedException('Invalid CSRF token.');
        }
    }

    private function getPage(Request $request): int
    {
        return max(1, (int) $request->query->get('page', 1));
    }

    /**
     * Never cached: the file may hold private data.
     */
    private function download(string $content, string $fileName): Response
    {
        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => SpreadsheetHelper::CONTENT_TYPE,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
