<?php

namespace App\Services\Push\Firebase;

use RuntimeException;

/** Firebase refused or couldn't be reached; the message is safe to show staff and clients. */
class FirebaseException extends RuntimeException {}
