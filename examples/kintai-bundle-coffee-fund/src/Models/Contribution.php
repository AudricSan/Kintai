<?php

declare(strict_types=1);

namespace kintai\Bundles\Installed\CoffeeFund\Models;

use Illuminate\Database\Eloquent\Model;

final class Contribution extends Model
{
    protected $table = 'coffee_fund_contributions';
    protected $guarded = [];
    public $timestamps = false;
}
