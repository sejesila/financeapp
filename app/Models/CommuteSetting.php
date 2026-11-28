<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommuteSetting extends Model
{
    protected $fillable = ['user_id', 'category_id', 'daily_fare'];

    protected $casts = ['daily_fare' => 'float'];

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    /** The user's settings, creating "Transport > Bike Commute" on first visit. */
    public static function forUser(int $userId): self
    {
        if ($existing = self::where('user_id', $userId)->first()) {
            return $existing;
        }

        $parent = Category::firstOrCreate(
            ['user_id' => $userId, 'name' => 'Transport', 'parent_id' => null],
            ['type' => 'expense', 'icon' => '🚌', 'is_active' => true]
        );

        $category = Category::firstOrCreate(
            ['user_id' => $userId, 'name' => 'Bike Commute', 'parent_id' => $parent->id],
            ['type' => 'expense', 'icon' => '🚲', 'is_active' => true]
        );

        return self::create([
            'user_id'              => $userId,
            'category_id'          => $category->id,
            'daily_fare'           => 500,
        ]);
    }
}
