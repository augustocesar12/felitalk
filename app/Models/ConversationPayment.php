<?php

namespace App\Models;

use App\Support\BrazilianMoney;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversationPayment extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'conversation_id',
        'department_id',
        'contact_id',
        'created_by',
        'product_id',
        'source',
        'event_cart_id',
        'provider',
        'payment_method',
        'status',
        'amount',
        'currency',
        'product_name',
        'unit_amount',
        'quantity',
        'provider_payment_id',
        'provider_customer_id',
        'external_reference',
        'description',
        'pix_copy_paste',
        'payment_url',
        'qr_code_base64',
        'qr_code_storage_disk',
        'qr_code_storage_path',
        'expires_at',
        'paid_at',
        'payer_snapshot',
        'provider_payload',
        'items_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'unit_amount' => 'integer',
            'quantity' => 'integer',
            'payer_snapshot' => 'array',
            'provider_payload' => 'array',
            'items_snapshot' => 'array',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            'pending' => 'Pendente',
            'paid' => 'Pago',
            'expired' => 'Expirado',
            'canceled' => 'Cancelado',
            'refunded' => 'Reembolsado',
            'failed' => 'Falhou',
        ];
    }

    public static function statusLabel(?string $status): string
    {
        return self::statusOptions()[$status ?? ''] ?? ucfirst((string) $status);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(DepartmentPaymentProduct::class, 'product_id');
    }

    public function eventCart(): BelongsTo
    {
        return $this->belongsTo(EventCart::class);
    }

    public function formattedAmount(): string
    {
        return BrazilianMoney::format($this->amount);
    }

    public function formattedUnitAmount(): string
    {
        return BrazilianMoney::format($this->unit_amount);
    }
}
