<?php

namespace App\Controller;

use App\Audit\JournalFilters;
use DH\Auditor\Auditor;
use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\RootQuery;
use DH\AuditorBundle\Viewer\HistoryRows;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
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
    public function index(
        Request $request,
        Reader $reader,
        HistoryRows $historyRows,
        Auditor $auditor,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] JournalFilters $filters = new JournalFilters(),
    ): Response {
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
        $after = $request->query->getString('after');
        // days as the audit stores them, in the timezone of the auditor
        $today = new \DateTimeImmutable('today', new \DateTimeZone($auditor->getConfiguration()->timezone));
        $query = new RootQuery('', '', array_map(static fn (string $class): array => [
            'entity' => $class,
            'query' => $reader->createQuery($class, ['page' => null, 'page_size' => null, ...$filters->queryOptions()]),
        ], $selected));
        foreach ($filters->filters() as $filter) {
            $query->addFilter($filter);
        }
        if ('' !== $after && !RootQuery::isCursor($after)) {
            throw new BadRequestHttpException('Invalid cursor.');
        }
        $page = $query->fetchTransactions(self::PAGE_SIZE, '' === $after ? null : $after);

        // the same filters, through the core read contract: the activity of the last 30 days, on the first page only
        // (the next pages would count the same actions again)
        $count = $byDay = null;
        if ('' === $after && [] !== $selected) {
            $criteria = $filters->criteria($selected, $today->modify('-29 days'));
            $count = $reader->count($criteria);
            $byDay = $reader->countActionsByDay($criteria);
        }

        return $this->render('audit/index.html.twig', [
            'rows' => $historyRows->build(HistoryGrouper::byTransaction($page->entries)),
            'entities' => array_map(static fn (string $class): string => substr($class, (int) strrpos($class, '\\') + 1), $entities),
            'entity' => isset($entities[$entity]) ? $entity : null,
            'filters' => $filters,
            'older_cursor' => $page->hasMore ? $page->lastCursor : null,
            'is_first_page' => '' === $after,
            'count' => $count,
            'days' => null === $byDay ? null : self::days($byDay, $today),
        ]);
    }

    /**
     * The actions of each of the last 30 days, days without action included, oldest first.
     *
     * @param array<string, int> $byDay
     *
     * @return array<string, int>
     */
    private static function days(array $byDay, \DateTimeImmutable $today): array
    {
        $days = [];
        for ($day = $today->modify('-29 days'); $day <= $today; $day = $day->modify('+1 day')) {
            $days[$day->format('Y-m-d')] = $byDay[$day->format('Y-m-d')] ?? 0;
        }

        return $days;
    }
}
