<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The catalogue of upcycled products (module "upcycling"): what the company shows buyers of the articles it makes out of
 * its waste, and what those buyers ask.
 *
 *  - one catalogue per company (upcycling_catalogues), reachable without an account by its secret link when public;
 *  - a product sheet per upcycled article (catalogue_products): description, price, photos (catalogue_product_photos),
 *    shown when published;
 *  - the requests buyers send from it (catalogue_requests), until they become a client order or are declined.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upcycling_catalogues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique('uq_uc_company')->constrained('companies', 'id', 'fk_uc_company')->restrictOnDelete();
            // The secret of the public link; a new one makes the old link stop working.
            $table->string('token', 64)->unique('uq_uc_token');
            $table->boolean('is_public')->default(false);
            $table->string('title', 191)->nullable();
            $table->string('intro', 2000)->nullable();
            $table->string('contact_email', 191)->nullable();
            $table->string('contact_phone', 30)->nullable();
            $table->datetimes();
        });

        Schema::create('catalogue_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_cp_company')->restrictOnDelete();
            $table->foreignId('article_id')->unique('uq_cp_article')->constrained('articles', 'id', 'fk_cp_article')->cascadeOnDelete();
            $table->boolean('is_published')->default(false);
            // The article's name unless the sheet says otherwise.
            $table->string('title', 191)->nullable();
            $table->string('description', 4000)->nullable();
            // Excluding tax, for one piece; none: on request.
            $table->decimal('price', 15, 3)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->unsignedInteger('min_quantity')->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->datetimes();
            $table->foreign('currency_code', 'fk_cp_currency')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['company_id', 'is_published'], 'ix_cp_published');
        });

        Schema::create('catalogue_product_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_cpp_company')->restrictOnDelete();
            $table->foreignId('catalogue_product_id')->constrained('catalogue_products', 'id', 'fk_cpp_product')->cascadeOnDelete();
            $table->foreignId('stored_file_id')->unique('uq_cpp_file')->constrained('stored_files', 'id', 'fk_cpp_file')->restrictOnDelete();
            $table->unsignedTinyInteger('position')->default(0);
            $table->datetimes();
            $table->index(['catalogue_product_id', 'position'], 'ix_cpp_product');
        });

        Schema::create('catalogue_requests', function (Blueprint $table) {
            $table->id();
            $table->publicUlid();
            $table->foreignId('company_id')->constrained('companies', 'id', 'fk_cr_company')->restrictOnDelete();
            // The product asked about; none: a question on the whole catalogue.
            $table->foreignId('article_id')->nullable()->constrained('articles', 'id', 'fk_cr_article')->nullOnDelete();
            $table->string('buyer_name', 191);
            $table->string('buyer_company', 191)->nullable();
            $table->string('email', 191);
            $table->string('phone', 30)->nullable();
            $table->char('country_code', 2)->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->string('message', 4000)->nullable();
            $table->enum('status', ['new', 'answered', 'converted', 'declined'])->default('new');
            // The client order it became.
            $table->foreignId('customer_order_id')->nullable()->constrained('customer_orders', 'id', 'fk_cr_order')->nullOnDelete();
            $table->string('notes', 1000)->nullable();
            $table->foreignId('handled_by_user_id')->nullable()->constrained('users', 'id', 'fk_cr_user')->nullOnDelete();
            $table->dateTime('handled_at')->nullable();
            $table->char('locale', 2)->nullable();
            $table->datetimes();
            $table->index(['company_id', 'status'], 'ix_cr_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_requests');
        Schema::dropIfExists('catalogue_product_photos');
        Schema::dropIfExists('catalogue_products');
        Schema::dropIfExists('upcycling_catalogues');
    }
};
