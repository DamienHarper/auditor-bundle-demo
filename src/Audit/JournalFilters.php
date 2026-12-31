<?php

namespace App\Audit;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\FieldValueFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\FilterInterface;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\ImpersonatorFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\JsonFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\NullFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\FieldValue;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The filters of /history on what an entry records (auditor 5.2): how the change was made (origin), by whom (a guest,
 * someone acting as another user), to which value, from which page (the route name of its extra data).
 *
 * The same filters narrow the journal (filters of the Doctrine reader on the merged audit tables) and its counts
 * (EntryCriteria of the core read contract, AuditStatisticsInterface).
 */
final readonly class JournalFilters
{
    /**
     * Blame origins, as BlameOrigin values, and their labels. A change made on the web by a guest has no firewall in
     * its blame: it is a "system" change.
     *
     * @var array<string, string>
     */
    public const array ORIGINS = [
        'http' => 'Signed-in users on the web',
        'console' => 'Commands',
        'messenger' => 'Workers',
        'agent' => 'AI agents',
        'system' => 'Everything else (guests…)',
    ];

    /** @var array<string, string> */
    public const array WHO = ['anonymous' => 'Nobody signed in', 'impersonated' => 'Someone acting as another user'];

    #[Assert\Choice(callback: 'origins', message: 'Unknown origin.')]
    public ?string $origin;

    #[Assert\Choice(callback: 'authors', message: 'Unknown author filter.')]
    public ?string $who;

    public ?string $field;

    public ?string $value;

    public ?string $route;

    /**
     * Mapped from the query string (#[MapQueryString]): blank means not set. A value is searched as typed, the spaces
     * of a stored text included.
     */
    public function __construct(?string $origin = null, ?string $who = null, ?string $field = null, ?string $value = null, ?string $route = null)
    {
        $this->origin = self::trimmed($origin);
        $this->who = self::trimmed($who);
        $this->field = self::trimmed($field);
        $this->value = null === $value || '' === trim($value) ? null : $value;
        $this->route = self::trimmed($route);
    }

    /**
     * @return list<string>
     */
    public static function origins(): array
    {
        return array_keys(self::ORIGINS);
    }

    /**
     * @return list<string>
     */
    public static function authors(): array
    {
        return array_keys(self::WHO);
    }

    #[Assert\Callback]
    public function validateFieldValue(ExecutionContextInterface $context): void
    {
        if ((null === $this->field) !== (null === $this->value)) {
            $context->buildViolation('A value needs its field, a field its value.')->atPath(null === $this->field ? 'field' : 'value')->addViolation();

            return;
        }
        if (null !== $this->field && null !== $this->value) {
            try {
                new FieldValueFilter($this->field, $this->value);
            } catch (InvalidArgumentException $exception) {
                $context->buildViolation($exception->getMessage())->atPath('field')->addViolation();
            }
        }
    }

    /**
     * Options of Reader::createQuery().
     *
     * @return array{blame_origin?: string}
     */
    public function queryOptions(): array
    {
        return null === $this->origin ? [] : ['blame_origin' => $this->origin];
    }

    /**
     * Filters of the Doctrine reader, for every audit table of the journal.
     *
     * @return list<FilterInterface>
     */
    public function filters(): array
    {
        $filters = [];
        if ('anonymous' === $this->who) {
            $filters[] = new NullFilter(Query::USER_ID);
        }
        if ('impersonated' === $this->who) {
            $filters[] = new ImpersonatorFilter();
        }
        if (null !== $this->field && null !== $this->value) {
            $filters[] = new FieldValueFilter($this->field, $this->value);
        }
        if (null !== $this->route) {
            $filters[] = new JsonFilter('extra_data', 'route', $this->route, '=', true);
        }

        return $filters;
    }

    /**
     * The same filters, as criteria of the core read contract.
     *
     * @param list<string> $entities
     */
    public function criteria(array $entities, ?\DateTimeImmutable $since = null): EntryCriteria
    {
        return new EntryCriteria(
            entities: $entities,
            since: $since,
            origins: null === $this->origin ? [] : [BlameOrigin::from($this->origin)->value],
            anonymous: 'anonymous' === $this->who,
            impersonated: 'impersonated' === $this->who,
            fieldValues: null !== $this->field && null !== $this->value ? [new FieldValue($this->field, $this->value)] : [],
            extraData: null === $this->route ? [] : ['route' => $this->route],
        );
    }

    /**
     * The filters set, as query parameters (kept from page to page).
     *
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        return array_filter(['origin' => $this->origin, 'who' => $this->who, 'field' => $this->field, 'value' => $this->value, 'route' => $this->route], static fn (?string $value): bool => null !== $value);
    }

    private static function trimmed(?string $value): ?string
    {
        return null === $value || '' === ($value = trim($value)) ? null : $value;
    }
}
