<?php

namespace App\Models;

use App\Support\BrazilianMoney;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DepartmentPaymentProduct extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'department_id',
        'name',
        'description',
        'amount',
        'requires_student_context',
        'is_active',
        'sort_order',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'requires_student_context' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ConversationPayment::class, 'product_id');
    }

    public function formattedAmount(): string
    {
        return BrazilianMoney::format($this->amount);
    }
}
