<?php

namespace App\Organizations;

/**
 * Something an admin asked for that organization management does not allow. The admin
 * controllers answer with it: the message, for the admin, as a 422 unless another status is
 * given. It is not an error in the app, so it is not logged.
 */
class OrganizationException extends \RuntimeException
{
    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($message, $status);
    }
}
