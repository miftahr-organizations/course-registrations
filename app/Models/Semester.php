<?php

namespace App\Models;

use Database\Factories\SemesterFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'name', 'start_date', 'end_date', 'is_active'])]
class Semester extends Model
{
    /** @use HasFactory<SemesterFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<CourseSection, $this>
     */
    public function sections(): HasMany
    {
        return $this->hasMany(CourseSection::class);
    }

    /**
     * The semester students are registering for now, if one is open.
     *
     * If two semesters are marked active by mistake, the latest one wins, so the whole
     * app (section list, enroll, drop) always agrees on one semester (TC02-22).
     */
    public static function current(): ?self
    {
        return self::query()->where('is_active', true)->latest('start_date')->latest('id')->first();
    }

    /**
     * Whether this is the one semester open for registration.
     */
    public function isCurrent(): bool
    {
        return self::current()?->is($this) ?? false;
    }
}
