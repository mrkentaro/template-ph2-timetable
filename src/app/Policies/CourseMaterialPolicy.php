<?php

namespace App\Policies;

use App\Models\CourseMaterial;
use App\Models\User;

class CourseMaterialPolicy
{
    public function download(User $user, CourseMaterial $material): bool
    {
        if ($user->is_admin) {
            return true;
        }

        return $user->entries()
            ->where('course_id', $material->course_id)
            ->where('status', 'approved')
            ->exists();
    }
}
