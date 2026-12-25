<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes; // Import the SoftDeletes trait

class MouvementType extends Model
{
    use SoftDeletes;

    public const MOVE = 1;
    public const LOAD = 2;
    public const RETURN = 3;
    public const TRANSFER = 4;
    public const RECEIPT = 5;
    public const EXIT = 6;
    public const ADJUSTMENT = 7;

    protected $dates = ['deleted_at'];
    protected $table = 'mouvement_types';
    protected $fillable = [
        'title',
    ];


    public function attributes()
    {
        return $this->hasMany(Mouvement::class,'mouvement_type_id', 'id');
    }
}
