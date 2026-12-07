<?php

namespace App\Enums;

/**
 * The step of a transfer that is running or was interrupted (`stock_transfers.pending_action`). Each step writes the
 * central document, then one store database, then the document again, so a step that stopped can be run again.
 */
enum StockTransferStep: string
{
    case Send = 'send';
    case Receive = 'receive';
    case Cancel = 'cancel';
}
