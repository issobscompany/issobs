<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What clients were sent about an invoice: proof packs and payment reminders (docs/getting-paid.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->unsignedBigInteger('client_id')->index();
            $table->string('kind', 20);                 // proof_pack | reminder
            $table->smallInteger('stage')->nullable();  // reminder: days from the due date (-3, 0, 7, ...)
            $table->string('via', 20)->default('email'); // email | whatsapp
            $table->string('sent_to', 500)->nullable();
            $table->decimal('amount', 14, 2)->default(0); // owed on the invoice when it was sent
            $table->unsignedBigInteger('user_id')->nullable(); // null: sent by the scheduler
            $table->timestamps();

            // One reminder per invoice per stage. Proof packs have no stage, so they can be sent again.
            $table->unique(['invoice_id', 'kind', 'stage'], 'invoice_notices_once');
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->boolean('payment_reminders')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_notices');
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('payment_reminders'));
    }
};
