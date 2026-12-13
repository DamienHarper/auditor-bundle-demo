<?php

namespace App\Controller;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\RootQuery;
use DH\AuditorBundle\Viewer\HistoryRows;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A journal of the whole blog built in the application: one line per action (a transaction, whatever the tables it
 * wrote to), most recent first, told as a phrase with the rows of the viewer.
 */
class AuditController extends AbstractController
{
    private const int PAGE_SIZE = 25;

    #[Route('/history', name: 'app_audit_history', methods: ['GET'])]
    public function index(Request $request, Reader $reader, HistoryRows $historyRows): Response
    {
        // the entities whose audits the user may read, keyed as in the URLs of the viewer ("App-Entity-Post")
        $entities = [];
        foreach ($reader->getReadableEntities() as $class) {
            $entities[str_replace('\\', '-', $class)] = $class;
        }
        // getString(): a parameter that is not a string is a bad request (400)
        $entity = $request->query->getString('entity');
        $selected = isset($entities[$entity]) ? [$entities[$entity]] : array_values($entities);

        // the audit tables merged into one history, read by whole transactions with an opaque cursor (keyset
        // pagination: a page never shifts while entries are written)
        $query = new RootQuery('', '', array_map(static fn (string $class): array => [
            'entity' => $class,
            'query' => $reader->createQuery($class, ['page' => null, 'page_size' => null]),
        ], $selected));
        $after = $request->query->getString('after');
        try {
            $page = $query->fetchTransactions(self::PAGE_SIZE, '' === $after ? null : $after);
        } catch (InvalidArgumentException) {
            throw new BadRequestHttpException('Invalid cursor.');
        }

        return $this->render('audit/index.html.twig', [
            'rows' => $historyRows->build(HistoryGrouper::byTransaction($page->entries)),
            'entities' => array_map(static fn (string $class): string => substr($class, (int) strrpos($class, '\\') + 1), $entities),
            'entity' => isset($entities[$entity]) ? $entity : null,
            'older_cursor' => $page->hasMore ? $page->lastCursor : null,
            'is_first_page' => '' === $after,
        ]);
    }
}
