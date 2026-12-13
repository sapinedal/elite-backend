<?php

namespace App\Http\Modules\Pilas\Models;

use App\Http\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Vaciado de concreto de una pila. */
class PilePour extends Model
{
    protected $table = 'pile_pours';

    protected $fillable = [
        'pile_id', 'date', 'theoretical_volume', 'actual_volume', 'fc', 'slump', 'remision', 'supplier', 'notes', 'user_id',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'theoretical_volume' => 'float',
        'actual_volume' => 'float',
    ];

    public function pile()
    {
        return $this->belongsTo(Pile::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
