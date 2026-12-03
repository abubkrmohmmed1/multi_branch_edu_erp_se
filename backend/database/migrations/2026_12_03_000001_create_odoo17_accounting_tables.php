<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('account_accounts')) {
            Schema::create('account_accounts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('code', 20);
                $table->string('name', 120);
                $table->string('account_type', 30); // asset_cash, asset_receivable, liability_payable, income, expense, equity
                $table->boolean('reconcile')->default(false);
                $table->timestamps();

                $table->unique(['branch_id', 'code']);
            });
        }

        if (!Schema::hasTable('account_journals')) {
            Schema::create('account_journals', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('branch_id')->index();
                $table->string('code', 10);
                $table->string('name', 100);
                $table->string('type', 20); // cash, bank, sale, payroll, general
                $table->unsignedBigInteger('default_account_id');
                $table->string('currency_code', 3);
                $table->timestamps();

                $table->unique(['branch_id', 'code']);
            });
        }

        if (!Schema::hasTable('account_moves')) {
            Schema::create('account_moves', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('branch_id')->index();
                $table->unsignedBigInteger('journal_id')->index();
                $table->string('name', 60);
                $table->string('move_type', 20); // entry, out_invoice, out_refund
                $table->string('state', 20)->default('draft'); // draft, posted, cancel
                $table->date('date');
                $table->string('ref', 120)->nullable();
                $table->string('currency_code', 3);
                $table->string('partner_type', 20)->nullable();
                $table->unsignedBigInteger('partner_id')->nullable();
                $table->unsignedBigInteger('reversed_entry_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('account_move_lines')) {
            Schema::create('account_move_lines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('move_id')->index();
                $table->unsignedBigInteger('branch_id')->index();
                $table->unsignedBigInteger('account_id')->index();
                $table->unsignedBigInteger('partner_id')->nullable();
                $table->string('name', 180);
                $table->decimal('debit', 14, 2)->default(0);
                $table->decimal('credit', 14, 2)->default(0);
                $table->decimal('balance', 14, 2)->default(0);
                $table->string('currency_code', 3);
                $table->decimal('amount_currency', 14, 2)->default(0);
                $table->boolean('reconciled')->default(false);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('bank_reconciliation_matches')) {
            Schema::create('bank_reconciliation_matches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('branch_id')->index();
                $table->unsignedBigInteger('bank_statement_id')->index();
                $table->unsignedBigInteger('payment_id')->nullable();
                $table->unsignedBigInteger('payment_notice_id')->nullable();
                $table->decimal('matched_amount', 14, 2);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('invoices')) {
            Schema::table('invoices', function (Blueprint $table) {
                if (!Schema::hasColumn('invoices', 'state')) {
                    $table->string('state', 20)->nullable()->default('posted');
                }
                if (!Schema::hasColumn('invoices', 'move_id')) {
                    $table->unsignedBigInteger('move_id')->nullable();
                }
            });
        }

        if (Schema::hasTable('bank_statements')) {
            Schema::table('bank_statements', function (Blueprint $table) {
                if (!Schema::hasColumn('bank_statements', 'reconciled')) {
                    $table->boolean('reconciled')->default(false);
                }
                if (!Schema::hasColumn('bank_statements', 'move_id')) {
                    $table->unsignedBigInteger('move_id')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bank_statements')) {
            Schema::table('bank_statements', function (Blueprint $table) {
                $cols = array_filter(['reconciled', 'move_id'], fn ($col) => Schema::hasColumn('bank_statements', $col));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('invoices')) {
            Schema::table('invoices', function (Blueprint $table) {
                $cols = array_filter(['state', 'move_id'], fn ($col) => Schema::hasColumn('invoices', $col));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        Schema::dropIfExists('bank_reconciliation_matches');
        Schema::dropIfExists('account_move_lines');
        Schema::dropIfExists('account_moves');
        Schema::dropIfExists('account_journals');
        Schema::dropIfExists('account_accounts');
    }
};
