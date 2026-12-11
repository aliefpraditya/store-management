<?php

namespace App\Models;

use OwenIt\Auditing\Models\Audit;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * An audit row of a model that lives in the central database. It is always written to the central `audits` table, never to the
 * `audits` table of whichever store database happens to be the default connection at that moment.
 */
class CentralAudit extends Audit
{
    use CentralConnection;
}
