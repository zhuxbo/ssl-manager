<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('certum_review_state')) {
            Schema::create('certum_review_state', function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary();
                $table->char('instance_id', 36)->charset('ascii');
                $table->unsignedBigInteger('source_revision')->default(0);
            });
        }

        if (! Schema::hasTable('certum_review_sources')) {
            Schema::create('certum_review_sources', function (Blueprint $table) {
                $table->char('source', 64)->charset('ascii')->primary();
                $table->dateTime('connected_at', 6);
            });
        }

        if (! Schema::hasTable('certum_review_bindings')) {
            Schema::create('certum_review_bindings', function (Blueprint $table) {
                $table->id();
                $table->char('source', 64)->charset('ascii');
                $table->unsignedBigInteger('upstream_order_id');
                $table->char('application_ref', 36)->charset('ascii');
                $table->char('origin_id', 36)->charset('ascii');
                $table->unsignedBigInteger('local_order_id')->index();
                $table->unsignedBigInteger('local_cert_id')->unique();
                $table->string('upstream_refer_id')->nullable();
                $table->string('downstream_refer_id')->nullable();
                $table->unique(['source', 'upstream_order_id', 'application_ref'], 'certum_review_binding_identity');
            });
        }

        if (! Schema::hasTable('certum_review_inbox')) {
            Schema::create('certum_review_inbox', function (Blueprint $table) {
                $table->id();
                $table->char('origin_id', 36)->charset('ascii');
                $table->char('event_id', 36)->charset('ascii');
                $table->char('application_ref', 36)->charset('ascii');
                $table->unsignedBigInteger('seq');
                $table->char('source', 64)->charset('ascii');
                $table->unsignedBigInteger('upstream_order_id');
                $table->unsignedBigInteger('local_order_id');
                $table->unsignedBigInteger('local_cert_id')->nullable()->index();
                $table->unsignedBigInteger('order_seq')->nullable();
                $table->char('payload_sha256', 64)->charset('ascii');
                $table->json('payload');
                $table->string('status', 24);
                $table->boolean('notify');
                $table->dateTime('received_at', 6);
                $table->unique(['origin_id', 'event_id']);
                $table->unique(['origin_id', 'application_ref', 'seq'], 'certum_review_application_seq');
                $table->unique(['local_order_id', 'order_seq']);
                $table->index(['source', 'upstream_order_id', 'status'], 'certum_review_pending_inbox');
            });
        }

        if (! Schema::hasTable('certum_review_cursors')) {
            Schema::create('certum_review_cursors', function (Blueprint $table) {
                $table->char('stream', 64)->charset('ascii')->primary();
                $table->char('source', 64)->charset('ascii');
                $table->unsignedBigInteger('upstream_order_id');
                $table->unsignedBigInteger('local_order_id')->index();
                $table->unsignedBigInteger('after')->default(0);
                $table->unsignedBigInteger('through')->nullable();
                $table->dateTime('checked_at', 6)->nullable();
                $table->index(['source', 'through']);
            });
        }

        if (! Schema::hasTable('certum_review_hints')) {
            Schema::create('certum_review_hints', function (Blueprint $table) {
                $table->id();
                $table->char('endpoint', 64)->charset('ascii');
                $table->char('source', 64)->charset('ascii');
                $table->char('delivery_key_hash', 64)->charset('ascii');
                $table->char('payload_sha256', 64)->charset('ascii');
                $table->unsignedBigInteger('upstream_order_id');
                $table->unsignedBigInteger('local_order_id')->nullable()->index();
                $table->char('origin_id', 36)->charset('ascii');
                $table->char('event_id', 36)->charset('ascii');
                $table->char('application_ref', 36)->charset('ascii');
                $table->json('response');
                $table->dateTime('received_at', 6);
                $table->dateTime('consumed_at', 6)->nullable();
                $table->index(['source', 'upstream_order_id', 'consumed_at'], 'certum_review_open_hints');
                $table->unique(['endpoint', 'source', 'delivery_key_hash'], 'certum_review_hint_identity');
            });
        }

        if (! Schema::hasTable('certum_review_notifications')) {
            Schema::create('certum_review_notifications', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('inbox_id')->index();
                $table->char('origin_id', 36)->charset('ascii');
                $table->char('event_id', 36)->charset('ascii');
                $table->unsignedBigInteger('user_id');
                $table->string('channel', 12);
                $table->unsignedBigInteger('destination_id')->nullable();
                $table->char('destination_sha256', 64)->charset('ascii')->nullable();
                $table->char('delivery_key', 64)->charset('ascii')->nullable()->unique();
                $table->unsignedBigInteger('notification_id')->nullable()->index();
                $table->string('status', 32);
                $table->dateTime('checked_at', 6)->nullable();
                $table->dateTime('created_at', 6);
                $table->dateTime('next_check_at', 6)->nullable();
                $table->unsignedSmallInteger('lookup_attempts')->default(0);
                $table->string('failure_reason', 32)->nullable();
                $table->unique(['origin_id', 'event_id', 'user_id', 'channel'], 'certum_review_delivery_identity');
                $table->index(['status', 'checked_at']);
            });
        }

        if (! Schema::hasTable('certum_review_order_streams')) {
            Schema::create('certum_review_order_streams', function (Blueprint $table) {
                $table->unsignedBigInteger('order_id')->primary();
                $table->unsignedBigInteger('through')->default(0);
            });
        }
    }
};
