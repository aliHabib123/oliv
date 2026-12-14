<?php

namespace App\Services\Billing;

/** Card 7.2: an extra can't be bought online as asked; the message says why, for the client. */
class ExtraNotBuyable extends \RuntimeException {}
