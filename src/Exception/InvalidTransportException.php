<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Exception;

/**
 * The transport of a mail (its DSN, or the name of a transport of the configuration) cannot be used.
 *
 * Its message never holds the DSN: it is logged on the recipient and shown in the back office, and a DSN holds the
 * password of the SMTP account.
 */
class InvalidTransportException extends \InvalidArgumentException
{
}
