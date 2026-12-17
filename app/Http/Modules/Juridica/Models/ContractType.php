<?php

namespace App\Http\Modules\Juridica\Models;

use Illuminate\Database\Eloquent\Model;

class ContractType extends Model
{
    protected $table = 'contract_types';

    protected $fillable = [
        'name',
        'code',
        'description',
        'requires_documents',
        'is_active',
    ];

    protected $casts = [
        'requires_documents' => 'boolean',
        'is_active' => 'boolean',
    ];
}
