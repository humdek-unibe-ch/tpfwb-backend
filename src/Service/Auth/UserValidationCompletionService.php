<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\Page;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Repository\SectionRepository;
use App\Service\CMS\DataService;
use App\Service\CMS\Effective\EffectiveFormFactory;
use App\Service\CMS\Effective\EffectivePageResolver;
use App\Service\CMS\Effective\FormInputValidator;
use App\Service\CMS\FormValidationService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Completes the account setup a validation link leads to: the extra inputs of
 * the validation form are checked first, then the account is activated, the
 * person sets a password and a name, and the inputs are saved through
 * {@see DataService} in the same transaction.
 */
class UserValidationCompletionService
{
    public function __construct(
        private readonly UserValidationService $userValidationService,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly TransactionService $transactionService,
        private readonly DataService $dataService,
        private readonly EffectivePageResolver $effectivePages,
        private readonly EffectiveFormFactory $effectiveFormFactory,
        private readonly FormInputValidator $formInputValidator,
        private readonly FormValidationService $formValidationService,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
    ) {
    }

    /**
     * @param string               $password   new password; empty keeps the current one
     * @param string|null          $name       new name; null or empty keeps the current one
     * @param array<string, mixed> $formInputs extra inputs of the validation form
     * @param int|null             $sectionId  section of the validation form that holds the inputs
     * @return User the user whose account is set up
     * @throws ServiceException 400 with the message of the token check when it fails; 404 when the user does not exist
     */
    public function complete(string $token, string $password, ?string $name, array $formInputs, ?int $sectionId): User
    {
        $accepted = ($formInputs !== [] && $sectionId !== null)
            ? $this->acceptInputs($sectionId, $formInputs)
            : null;

        $this->entityManager->beginTransaction();
        try {
            $validationResult = $this->userValidationService->validateToken($token);
            if (!$validationResult['success']) {
                $messageKey = $validationResult['message_key'] ?? null;
                $messageKey = is_string($messageKey) ? $messageKey : 'server.validation.token_failed';

                throw ServiceException::keyed(substr($messageKey, strrpos($messageKey, '.') + 1), $messageKey, Response::HTTP_BAD_REQUEST);
            }

            $userId = isset($validationResult['user_id']) && is_numeric($validationResult['user_id']) ? (int) $validationResult['user_id'] : 0;
            $user = $this->entityManager->getRepository(User::class)->find($userId);
            if (!$user) {
                throw ServiceException::keyed('user_not_found', 'server.auth.user_not_found', Response::HTTP_NOT_FOUND);
            }

            if ($password) {
                $hashedPassword = $this->passwordHasher->hashPassword($user, $password);
                $user->setPassword($hashedPassword);
            }

            if ($name) {
                $user->setName($name);
            }

            $this->entityManager->flush();
            $this->transactionService->logTransaction(
                'update',
                LookupService::TRANSACTION_BY_BY_USER,
                'users',
                $userId,
                false,
                json_encode([
                    'action' => 'account_validation_completed',
                    'email' => $user->getEmail(),
                    'name' => $user->getName(),
                    'has_password' => !empty($password),
                    'has_form_inputs' => $accepted !== null,
                    'section_id' => $sectionId
                ]) ?: null
            );

            if ($accepted !== null) {
                $this->saveUserFormInputs($userId, $accepted['data'], $accepted['labels'], (int) $sectionId);
            }

            $this->entityManager->commit();

            return $user;
        } catch (\Throwable $e) {
            if ($this->entityManager->getConnection()->isTransactionActive()) {
                $this->entityManager->rollback();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $formInputs
     * @return array{data: array<string, mixed>, labels: array<string, string>}
     */
    private function acceptInputs(int $sectionId, array $formInputs): array
    {
        $page = $this->pageShowing($sectionId);
        $effective = $this->effectivePages->forPage($page, false);
        if ($effective->styleOf($sectionId) !== 'validate') {
            throw ServiceException::keyed('invalid_section', 'server.validation.invalid_section', Response::HTTP_BAD_REQUEST);
        }

        $form = $this->effectiveFormFactory->build(
            $effective,
            $sectionId,
            fn (array $row): bool => $this->formValidationService->conditionHolds($effective, $row),
        );
        $accepted = $this->formInputValidator->accept($form, $formInputs, [], true);

        return [
            'data' => $accepted['data'],
            'labels' => $accepted['labels'],
        ];
    }

    private function pageShowing(int $sectionId): Page
    {
        $pageIds = $this->sectionRepository->getPageIdsContainingSection($sectionId);
        $chosen = null;
        foreach ($pageIds as $pageId) {
            $page = $this->pageRepository->find($pageId);
            if (!$page instanceof Page) {
                continue;
            }
            if ($page->getKeyword() === 'validate') {
                return $page;
            }
            $chosen ??= $page;
        }
        if ($chosen instanceof Page) {
            return $chosen;
        }

        throw ServiceException::keyed('invalid_section', 'server.validation.invalid_section', Response::HTTP_BAD_REQUEST);
    }

    /**
     * Save user form inputs to data_tables
     *
     * Uses `DataService` rather than legacy save helpers so configured actions are
     * evaluated and scheduled consistently for validation-form submissions.
     *
     * @param array<string, mixed>  $data   accepted values keyed by storage key
     * @param array<string, string> $labels storage key => input name
     */
    private function saveUserFormInputs(int $userId, array $data, array $labels, int $sectionId): void
    {
        if ($sectionId < 1) {
            throw ServiceException::keyed('invalid_section', 'server.validation.invalid_section', Response::HTTP_BAD_REQUEST);
        }

        $this->dataService->saveData(
            'user_validation_inputs',
            $data + ['id_users' => $userId],
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            null,
            false,
            $labels
        );
    }
}
