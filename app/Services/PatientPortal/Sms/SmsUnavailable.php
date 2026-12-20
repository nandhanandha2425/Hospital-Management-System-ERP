<?php

namespace App\Services\PatientPortal\Sms;

use RuntimeException;

/** No SMS could be sent. The message never includes the mobile number or the code. */
final class SmsUnavailable extends RuntimeException {}
