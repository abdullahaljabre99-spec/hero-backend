<?php

namespace App\Domain\Termination\Models;

use App\Domain\Termination\Concerns\ScopedToCompany;
use Illuminate\Database\Eloquent\Model;

/** Company classification of a financial request type as advance | loan | liability in settlements. */
class TerminationLiabilityCategory extends Model
{
    use ScopedToCompany;

    protected $fillable = ['company_id', 'financial_request_type_id', 'category'];
}
