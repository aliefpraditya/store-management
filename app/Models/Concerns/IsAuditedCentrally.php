<?php

namespace App\Models\Concerns;

use App\Models\CentralAudit;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use OwenIt\Auditing\Auditable;

/**
 * Auditing for a model of the central database ({@see Auditable} with the audits kept centrally). The package writes an
 * audit to the connection of its audit model, which is the default connection, and while a store is open that is the store
 * database: a change to a user, a role or a store made inside a store would be audited in that store's database.
 */
trait IsAuditedCentrally
{
    use Auditable;

    /**
     * @return MorphMany<CentralAudit, $this>
     */
    public function audits(): MorphMany
    {
        return $this->morphMany(CentralAudit::class, 'auditable');
    }
}
