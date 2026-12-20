<?php

namespace App\Services\Setup;

use App\Models\SetupStepRule;
use App\Models\SetupStepRuleChange;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use WeakMap;

/**
 * Card 10.10: which Setup steps every client must do before "Submit my app", chosen by staff on the
 * Setup rules page. Only the before-publish steps can be made optional; the critical steps always
 * stay required (the portal lock and the build need them). A step staff never changed is required.
 *
 * An optional step still shows on the client's Setup list with its button, but it is not counted
 * in progress, steps left or readiness (SetupChecklist). Every change is also kept for good in
 * setup_step_rule_changes; its latest id is the rules' generation, which every client's cached
 * Setup progress is keyed by (SetupProgress), so a save makes every client's progress new at once.
 *
 * The rules and their generation are read together, in one query, once per request (keyed by the
 * request, as SetupStatusMemo, so a queue worker or a test reads them afresh): progress worked out
 * from these rules is always cached under their own generation.
 */
class SetupRules
{
    /** The steps staff may make optional. */
    public const CAN_BE_OPTIONAL = SetupChecklist::BEFORE_PUBLISH;

    /** @var WeakMap<Request, array{optional: list<string>, generation: int}> */
    private WeakMap $byRequest;

    public function __construct()
    {
        $this->byRequest = new WeakMap;
    }

    /**
     * The steps staff made optional, in Setup order.
     *
     * @return list<string>
     */
    public function optional(): array
    {
        return $this->load()['optional'];
    }

    /**
     * The id of the latest rule change (0 before any): changes with every save, and lives in the
     * database, so nothing evicted from the cache can bring back progress worked out under old rules.
     */
    public function generation(): int
    {
        return $this->load()['generation'];
    }

    /** @return array{optional: list<string>, generation: int} */
    private function load(): array
    {
        $request = request();

        if (! isset($this->byRequest[$request])) {
            // One statement, so the rules and their generation are read at the same moment.
            $rows = SetupStepRuleChange::query()->toBase()
                ->selectRaw("'' as step, 1 as required, coalesce(max(id), 0) as generation")
                ->unionAll(SetupStepRule::query()->toBase()->selectRaw('step, required, 0 as generation'))
                ->get();

            $this->byRequest[$request] = [
                'optional' => array_values(array_intersect(
                    self::CAN_BE_OPTIONAL,
                    $rows->filter(fn (object $row): bool => $row->step !== '' && ! (bool) $row->required)->pluck('step')->all(),
                )),
                'generation' => (int) $rows->firstWhere('step', '')->generation,
            ];
        }

        return $this->byRequest[$request];
    }

    public function isOptional(string $step): bool
    {
        return in_array($step, $this->optional(), true);
    }

    /**
     * Saves whether each step is required, recording who changed it, with a history entry for each
     * step whose rule changes (only those). Every client's Setup progress is worked out again afterwards.
     *
     * @param  array<string, bool>  $required  step key => required
     *
     * @throws InvalidArgumentException for a critical or unknown step
     */
    public function save(array $required, User $by): void
    {
        foreach (array_keys($required) as $step) {
            if (! in_array($step, self::CAN_BE_OPTIONAL, true)) {
                throw new InvalidArgumentException(in_array($step, SetupChecklist::CRITICAL, true)
                    ? "The {$step} step is always required."
                    : "There is no Setup step called {$step}.");
            }
        }

        $optional = $this->optional();
        $changed = array_filter($required, fn (bool $isRequired, string $step): bool => $isRequired === in_array($step, $optional, true), ARRAY_FILTER_USE_BOTH);

        if ($changed === []) {
            return;
        }

        DB::transaction(function () use ($changed, $by): void {
            foreach ($changed as $step => $isRequired) {
                SetupStepRule::updateOrCreate(['step' => $step], ['required' => $isRequired, 'updated_by' => $by->id]);
                SetupStepRuleChange::create(['step' => $step, 'required' => $isRequired, 'changed_by' => $by->id]);
            }
        });

        $this->forget();
    }

    /**
     * The latest changes, newest first, with who made them.
     *
     * @return Collection<int, SetupStepRuleChange>
     */
    public function recentChanges(int $limit = 5): Collection
    {
        return SetupStepRuleChange::with('changer')->latest('id')->limit($limit)->get();
    }

    /** After a save (or a test writing rules): this request reads the rules, and their generation, again. */
    public function forget(): void
    {
        unset($this->byRequest[request()]);
    }
}
