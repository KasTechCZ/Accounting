<?php declare(strict_types=1);

namespace App\Model\Customer;


/** A customer with the same IČO already exists in the company. */
final class DuplicateCustomerException extends \Exception
{
}
