<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\DocumentTemplates\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Foresi\DocumentTemplates\Application\DocumentFilter;
use Foresi\DocumentTemplates\Application\DocumentsStore;
use Foresi\DocumentTemplates\Domain\Document;
use Foresi\DocumentTemplates\Domain\DocumentLink;
use Foresi\DocumentTemplates\Domain\DocumentTemplate;
use Foresi\DocumentTemplates\Domain\DocumentType;
use Foresi\DocumentTemplates\Domain\Signer;
use Foresi\DocumentTemplates\Domain\TemplateVersion;
use Foresi\Shared\Domain\Id;

final readonly class DoctrineDocumentsStore implements DocumentsStore
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function type(string $id): ?DocumentType
    {
        return Id::isValid($id) ? $this->em->find(DocumentType::class, $id) : null;
    }

    public function typeByCode(string $code): ?DocumentType
    {
        return $this->em->getRepository(DocumentType::class)->findOneBy(['code' => $code]);
    }

    public function types(bool $withArchived): array
    {
        $query = $this->em->createQueryBuilder()->select('t')->from(DocumentType::class, 't')->orderBy('t.name')->addOrderBy('t.id');
        if (!$withArchived) {
            $query->andWhere('t.archivedAt IS NULL');
        }

        /* @var list<DocumentType> */
        return $query->getQuery()->getResult();
    }

    public function template(string $id): ?DocumentTemplate
    {
        return Id::isValid($id) ? $this->em->find(DocumentTemplate::class, $id) : null;
    }

    public function templates(?string $typeId, bool $withArchived): array
    {
        $query = $this->em->createQueryBuilder()->select('t')->from(DocumentTemplate::class, 't')->orderBy('t.name')->addOrderBy('t.id');
        if (null !== $typeId) {
            $query->andWhere('t.typeId = :type')->setParameter('type', $typeId);
        }
        if (!$withArchived) {
            $query->andWhere('t.archivedAt IS NULL');
        }

        /* @var list<DocumentTemplate> */
        return $query->getQuery()->getResult();
    }

    public function version(string $id): ?TemplateVersion
    {
        return Id::isValid($id) ? $this->em->find(TemplateVersion::class, $id) : null;
    }

    public function latestVersion(string $templateId): ?TemplateVersion
    {
        return $this->versions($templateId)[0] ?? null;
    }

    public function versions(string $templateId): array
    {
        /* @var list<TemplateVersion> */
        return $this->em->createQueryBuilder()->select('v')->from(TemplateVersion::class, 'v')
            ->where('v.templateId = :template')->setParameter('template', $templateId)
            ->orderBy('v.number', \SortDirection::Descending)
            ->getQuery()->getResult();
    }

    public function document(string $id): ?Document
    {
        return Id::isValid($id) ? $this->em->find(Document::class, $id) : null;
    }

    public function documents(DocumentFilter $filter): array
    {
        $query = $this->em->createQueryBuilder()->select('d')->from(Document::class, 'd')
            ->orderBy('d.createdAt', \SortDirection::Descending)->addOrderBy('d.id', \SortDirection::Descending)
            ->setMaxResults(min(max(1, $filter->limit), DocumentFilter::MAX_LIMIT))->setFirstResult(max(0, $filter->offset))
            ->where($filter->trashed ? 'd.trashedAt IS NOT NULL' : 'd.trashedAt IS NULL');
        if (null !== $filter->typeId) {
            $query->andWhere('d.typeId = :type')->setParameter('type', $filter->typeId);
        }
        if ($filter->status instanceof \Foresi\DocumentTemplates\Domain\DocumentStatus) {
            $query->andWhere('d.status = :status')->setParameter('status', $filter->status->value);
        }
        if ('' !== trim($filter->text)) {
            $query->andWhere("LOWER(d.title) LIKE :text ESCAPE '!'")
                ->setParameter('text', '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($filter->text))).'%');
        }
        if (null !== $filter->linkKind && null !== $filter->linkId) {
            $query->andWhere('d.id IN (SELECT IDENTITY(l.document) FROM '.DocumentLink::class.' l WHERE l.kind = :kind AND l.targetId = :target)')
                ->setParameter('kind', $filter->linkKind)->setParameter('target', $filter->linkId);
        }

        /* @var list<Document> */
        return $query->getQuery()->getResult();
    }

    public function links(Document $document): array
    {
        /* @var list<DocumentLink> */
        return $this->em->createQueryBuilder()->select('l')->from(DocumentLink::class, 'l')
            ->where('l.document = :document')->setParameter('document', $document)
            ->orderBy('l.kind')->addOrderBy('l.targetId')
            ->getQuery()->getResult();
    }

    public function signers(Document $document): array
    {
        /* @var list<Signer> */
        return $this->em->createQueryBuilder()->select('s')->from(Signer::class, 's')
            ->where('s.document = :document')->setParameter('document', $document)
            ->orderBy('s.order')->addOrderBy('s.id')
            ->getQuery()->getResult();
    }

    public function signer(Document $document, string $signerId): ?Signer
    {
        $signer = Id::isValid($signerId) ? $this->em->find(Signer::class, $signerId) : null;

        return $signer instanceof Signer && $signer->documentId() === $document->id() ? $signer : null;
    }

    public function add(DocumentType|DocumentTemplate|TemplateVersion|Document|DocumentLink|Signer $record): void
    {
        $this->em->persist($record);
    }

    public function remove(DocumentLink|Signer $record): void
    {
        $this->em->remove($record);
    }
}
