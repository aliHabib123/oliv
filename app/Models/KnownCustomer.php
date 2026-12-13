<?php

namespace App\Models;

use App\Services\Commerce\Data\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shopper who signed in to the client's app (card 3.10), so the portal can find them by
 * email to send a push. `customer_id` is the store's opaque customer id.
 */
class KnownCustomer extends Model
{
    protected $fillable = [
        'tenant_id',
        'customer_id',
        'email',
        'first_name',
        'last_name',
        'last_seen_at',
    ];

    protected $casts = [
        'last_seen_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public static function remember(Tenant $tenant, Customer $customer): self
    {
        return static::updateOrCreate(
            ['tenant_id' => $tenant->id, 'customer_id' => $customer->id],
            [
                'email' => $customer->email,
                'first_name' => $customer->firstName,
                'last_name' => $customer->lastName,
                'last_seen_at' => now(),
            ],
        );
    }

    /**
     * The client's shoppers whose email or name contains $term, most recently seen first.
     *
     * @return array<string, string> customer id => label
     */
    public static function search(Tenant $tenant, string $term, int $limit = 20): array
    {
        $term = trim($term);

        if ($term === '') {
            return [];
        }

        $like = "%{$term}%";

        return static::where('tenant_id', $tenant->id)
            ->where(fn ($query) => $query
                ->where('email', 'like', $like)
                ->orWhere('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like))
            ->orderByDesc('last_seen_at')
            ->limit($limit)
            ->get()
            ->mapWithKeys(fn (self $customer) => [$customer->customer_id => $customer->label()])
            ->all();
    }

    public function name(): ?string
    {
        return trim("{$this->first_name} {$this->last_name}") ?: null;
    }

    public function label(): string
    {
        return ($name = $this->name()) ? "{$name} <{$this->email}>" : $this->email;
    }
}
