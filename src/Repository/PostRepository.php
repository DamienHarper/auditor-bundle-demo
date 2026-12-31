<?php

namespace App\Repository;

use App\Entity\Author;
use App\Entity\Post;
use App\Entity\PostStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Post>
 */
class PostRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Post::class);
    }

    /**
     * @return Post[]
     */
    public function findPublished(): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.status = :status')
            ->setParameter('status', PostStatus::Published)
            ->leftJoin('p.author', 'a')
            ->leftJoin('p.tags', 't')
            ->addSelect('a', 't')
            ->orderBy('p.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Archives the published posts of an author with one UPDATE statement, which the unit of work does not see: the
     * entries of the audit trail come from the "direct_queries" option of Post (config/packages/dh_auditor.yaml).
     *
     * @return int the number of posts archived
     */
    public function archivePublishedOf(Author $author): int
    {
        return $this->createQueryBuilder('p')
            ->update()
            ->set('p.status', ':archived')
            ->andWhere('p.author = :author')
            ->andWhere('p.status = :published')
            ->setParameter('archived', PostStatus::Archived)
            ->setParameter('author', $author)
            ->setParameter('published', PostStatus::Published)
            ->getQuery()
            ->execute();
    }
}
