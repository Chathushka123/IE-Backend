<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/** Four are seeded by migration, users can add more; read and created through the generic endpoints. */
class BaseSkillCategory extends Model
{
    protected $fillable = [
        'name',
    ];

    public function baseSkills()
    {
        return $this->hasMany(BaseSkill::class, 'base_skill_category_id');
    }
}
