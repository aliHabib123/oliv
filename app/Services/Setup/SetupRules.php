<?php

namespace App\Services\Setup;

use App\Models\SetupStepRule;
use App\Models\User;
use App\Services\Apps\SetupProgress;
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
 * in progress, steps left or readiness (SetupChecklist). The rules apply to every client, so a save
 * forgets every client's cached Setup progress at once (SetupProgress::forgetAll()).
 *
 * Read once per request (keyed by the request, as SetupStatusMemo, so a queue worker or a test
 * reads them afresh).
 */
class SetupRules
{
    /** The steps staff may make optional. */
    public const CAN_BE_OPTIONAL = SetupChecklist::BEFORE_PUBLISH;

    /** @var WeakMap<Request, list<string>> */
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
        $request = request();

        return $this->byRequest[$request] ??= array_values(array_intersect(
            self::CAN_BE_OPTIONAL,
            SetupStepRule::where('required', false)->pluck('step')->all(),
        ));
    }

    public function isOptional(string $step): bool
    {
        return in_array($step, $this->optional(), true);
    }

    /**
     * Saves whether each step is required, recording who changed it. Only steps whose rule changes
     * get a new date and name. Every client's Setup progress is worked out again afterwards.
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
            }
        });

        $this->forget();
    }

    /** The last change, with who made it, or null while every step has its default. */
    public function lastChange(): ?SetupStepRule
    {
        return SetupStepRule::with('updater')->latest('updated_at')->latest('id')->first();
    }

    /** After a save: this request reads the new rules and every client's cached progress is worked out again. */
    public function forget(): void
    {
        unset($this->byRequest[request()]);
        SetupProgress::forgetAll();
    }
}
