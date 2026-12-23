<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS\Admin;

use App\Entity\Section;
use App\Entity\SectionsHierarchy;
use App\Entity\Style;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\Core\LookupService;
use App\Service\Revision\RevisionJournal;
use App\Tests\Support\Factories\PageSectionFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Publishing refuses two inputs of one form that share a name.
 */
final class PageInputNameCheckTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private PageSectionFactory $pages;
    private PageVersionService $versions;
    private RevisionJournal $journal;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $acl = $container->get(ACLService::class);
        $lookup = $container->get(LookupService::class);
        $cache = $container->get(CacheService::class);
        self::assertInstanceOf(ACLService::class, $acl);
        self::assertInstanceOf(LookupService::class, $lookup);
        self::assertInstanceOf(CacheService::class, $cache);
        $this->pages = new PageSectionFactory($em, $acl, $lookup, $cache);
        $versions = $container->get(PageVersionService::class);
        $journal = $container->get(RevisionJournal::class);
        self::assertInstanceOf(PageVersionService::class, $versions);
        self::assertInstanceOf(RevisionJournal::class, $journal);
        $this->versions = $versions;
        $this->journal = $journal;

        $admin = $em->getRepository(User::class)->findOneBy(['email' => \App\DataFixtures\Test\QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $tokenStorage = $container->get(TokenStorageInterface::class);
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
    }

    public function testEqualNamesInOneFormAreRefused(): void
    {
        [$page, $form] = $this->pages->createFormPage('qa_dup_mood_one', openAccess: true);
        $this->addInput($form, 'qa_dup_a', 'mood', 10);
        $this->addInput($form, 'qa_dup_b', 'mood', 20);
        $pageId = (int) $page->getId();
        $before = $this->journal->currentVersion('page', $pageId);

        try {
            $this->versions->createAndPublishVersion($pageId);
            self::fail('Publishing two inputs named mood must be refused');
        } catch (\App\Exception\ServiceException $e) {
            self::assertSame(Response::HTTP_CONFLICT, $e->getCode());
            self::assertSame('duplicate_input_name', $e->getMessage());
            $data = $e->getData() ?? [];
            self::assertSame(['mood'], $data['names'] ?? null);
        }

        self::assertSame($before, $this->journal->currentVersion('page', $pageId));
        $this->em->refresh($page);
        self::assertNull($page->getPublishedVersion());
    }

    public function testEqualNamesInTwoFormsAreFine(): void
    {
        $page = $this->pages->createPage('qa_dup_mood_two', true);
        $formA = $this->pages->createSection('qa_dup_form_a', 'form-record');
        $formB = $this->pages->createSection('qa_dup_form_b', 'form-record');
        $this->pages->linkSectionToPage($page, $formA, 10);
        $this->pages->linkSectionToPage($page, $formB, 20);
        $this->addInput($formA, 'qa_dup_a2', 'mood', 10);
        $this->addInput($formB, 'qa_dup_b2', 'mood', 10);

        $info = $this->versions->createAndPublishVersion((int) $page->getId());
        self::assertSame(1, $info->version);
    }

    private function addInput(Section $form, string $sectionName, string $inputName, int $position): Section
    {
        $style = $this->em->getRepository(Style::class)->findOneBy(['name' => 'text-input']);
        self::assertInstanceOf(Style::class, $style);
        $input = new Section();
        $input->setName($sectionName);
        $input->setStyle($style);
        $this->em->persist($input);
        $link = new SectionsHierarchy();
        $link->setParentSection($form);
        $link->setChildSection($input);
        $link->setPosition($position);
        $this->em->persist($link);
        $this->em->flush();
        $this->pages->setSectionField($input, 'name', $inputName);

        return $input;
    }
}
