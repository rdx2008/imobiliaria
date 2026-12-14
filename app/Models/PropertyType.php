<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Tipos de imóvel globais da plataforma (somente leitura pelo painel). */
class PropertyType extends Model
{
    public $timestamps = false;

    protected $fillable = [];
}
