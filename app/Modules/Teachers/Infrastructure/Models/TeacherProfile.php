<?php

declare(strict_types=1);

namespace App\Modules\Teachers\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class TeacherProfile extends Model
{
    protected $table = 'teacher_profiles';

    protected $fillable = ['user_id', 'display_name_ar', 'display_name_en', 'bio_ar', 'bio_en', 'languages', 'is_published', 'verified_at'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'languages' => 'array', 'is_published' => 'boolean', 'verified_at' => 'datetime'];
    }
}
