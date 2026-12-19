<?php

namespace App\Services;

use RuntimeException;

/** Card 10.4: "Approve test version" or "Report a problem" was refused; the message is written for the client. */
class TestFeedbackRefused extends RuntimeException {}
