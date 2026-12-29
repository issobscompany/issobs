<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A proof pack or payment reminder sent to a client about one invoice. */
class InvoiceNotice extends Model
{
    public const PROOF_PACK = 'proof_pack';
    public const REMINDER = 'reminder';

    protected $fillable = ['invoice_id', 'client_id', 'kind', 'stage', 'via', 'sent_to', 'amount', 'user_id'];

    protected $casts = ['amount' => 'float', 'stage' => 'integer'];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
