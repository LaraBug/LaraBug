<?php

declare(strict_types=1);

namespace LaraBug\Console;

/**
 * The entries of one kind a run keeps, however many it made.
 *
 * A request keeps its first hundred queries and counts the rest, which is
 * enough for something over in a second. A nightly import runs tens of
 * thousands, and the two questions asked of it are which statement was slow
 * and whether one ran over and over. Its first hundred answer neither.
 *
 * So up to the cap every entry is kept, in order, exactly as a request keeps
 * them, and a run that makes few pays for nothing else. Past it an entry only
 * gets in by taking the place of one that says less:
 *
 * - A shape kept more than twice gives up its lightest copy before anything
 *   else does. Two copies are enough to show that it repeats, and the two left
 *   standing are its heaviest.
 * - A shape not yet kept twice takes such a copy whatever it weighs itself, so
 *   a statement that first runs at the ten thousandth query is still seen.
 * - Once nothing is kept more than twice, only a heavier entry gets in: over
 *   the lightest entry of all when its shape is not yet kept twice, over the
 *   lightest of its own shape when it is.
 *
 * The shape is what makes two entries the same statement or the same call, and
 * the weight is how long one took. What does not get in is counted and never
 * held, so memory stays at the cap whatever the run does. Deciding is a few
 * lookups: which entries can be replaced is only worked out again after one
 * was.
 */
class CappedEntries
{
    /** @var array<int, array<string, mixed>> In the order they were made. */
    protected array $entries = [];

    /** @var array<int, string> */
    protected array $shapes = [];

    /** @var array<int, float> */
    protected array $weights = [];

    /** @var array<string, int> How many entries of each shape are kept, once the cap is reached. */
    protected array $copies = [];

    /** @var array<string, int> The lightest kept entry of each shape. */
    protected array $lightestOf = [];

    protected ?int $lightest = null;

    /** The lightest kept entry among the shapes kept more often than a repeat needs. */
    protected ?int $lightestSpare = null;

    protected int $copiesThatShowARepeat = 2;

    protected int $next = 0;

    protected int $dropped = 0;

    public function __construct(protected readonly int $cap)
    {
    }

    public function isFull(): bool
    {
        return count($this->entries) >= $this->cap;
    }

    /**
     * True when the cap is zero, which is how a kind is switched off.
     */
    public function keepsNothing(): bool
    {
        return $this->cap <= 0;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public function add(array $entry, string $shape, float $weight): void
    {
        if (! $this->isFull()) {
            $this->keep($entry, $shape, $weight);

            if ($this->isFull()) {
                $this->index();
            }

            return;
        }

        // Counted either way: this entry when it does not get in, the one it
        // replaces when it does.
        $this->dropped++;

        $replaced = $this->replaceableBy($shape, $weight);

        if ($replaced === null) {
            return;
        }

        unset($this->entries[$replaced], $this->shapes[$replaced], $this->weights[$replaced]);

        $this->keep($entry, $shape, $weight);

        $this->index();
    }

    /**
     * Count an entry that was never built, for a kind whose entries cost too
     * much to build only to be turned away.
     */
    public function drop(): void
    {
        $this->dropped++;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        return array_values($this->entries);
    }

    public function dropped(): int
    {
        return $this->dropped;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    protected function keep(array $entry, string $shape, float $weight): void
    {
        $this->entries[$this->next] = $entry;
        $this->shapes[$this->next] = $shape;
        $this->weights[$this->next] = $weight;

        $this->next++;
    }

    /**
     * The kept entry this one may take the place of, or null when it says no
     * more than what is already kept.
     */
    protected function replaceableBy(string $shape, float $weight): ?int
    {
        if (($this->copies[$shape] ?? 0) < $this->copiesThatShowARepeat) {
            return $this->lightestSpare ?? $this->whenLighterThan($weight, $this->lightest);
        }

        return $this->whenLighterThan($weight, $this->lightestSpare)
            ?? $this->whenLighterThan($weight, $this->lightestOf[$shape] ?? null);
    }

    protected function whenLighterThan(float $weight, ?int $kept): ?int
    {
        if ($kept === null) {
            return null;
        }

        return $this->weights[$kept] < $weight ? $kept : null;
    }

    /**
     * Work out which entries can be replaced. One pass over what is kept, and
     * only when what is kept has changed.
     *
     * Among equally light entries the last one made is the one to go, so the
     * first sight of a shape is what stays on the timeline.
     */
    protected function index(): void
    {
        $copies = array_count_values($this->shapes);
        $shapes = $this->shapes;

        $lightest = null;
        $lightestWeight = INF;

        $lightestSpare = null;
        $lightestSpareWeight = INF;

        $lightestOf = [];
        $lightestWeightOf = [];

        foreach ($this->weights as $key => $weight) {
            $shape = $shapes[$key];

            if ($weight <= $lightestWeight) {
                $lightest = $key;
                $lightestWeight = $weight;
            }

            if ($weight <= ($lightestWeightOf[$shape] ?? INF)) {
                $lightestOf[$shape] = $key;
                $lightestWeightOf[$shape] = $weight;
            }

            if ($weight <= $lightestSpareWeight && $copies[$shape] > $this->copiesThatShowARepeat) {
                $lightestSpare = $key;
                $lightestSpareWeight = $weight;
            }
        }

        $this->copies = $copies;
        $this->lightest = $lightest;
        $this->lightestSpare = $lightestSpare;
        $this->lightestOf = $lightestOf;
    }
}
