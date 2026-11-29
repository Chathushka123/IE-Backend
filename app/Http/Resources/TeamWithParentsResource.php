<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class TeamWithParentsResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'section_id' => $this->section_id,
            'department_id' => $this->department_id,
            'factory_id' => $this->factory_id,
            'is_active' => $this->is_active,
            'working_minutes_per_day' => $this->working_minutes_per_day,
            'target_efficiency_pct' => $this->target_efficiency_pct,
            'created_by_id' => $this->created_by_id,
            'updated_by_id' => $this->updated_by_id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'section' => $this->whenLoaded('section'),
            'department' => $this->whenLoaded('department'),
            'factory' => $this->whenLoaded('factory'),
        ];
    }
}
