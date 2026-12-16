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
                $table->boolean('mail_lane')->default(false);
                $table->unsignedBigInteger('merged_seq')->nullable();
                $table->unique(['origin_id', 'event_id']);
                $table->unique(['origin_id', 'application_ref', 'mail_lane', 'seq'], 'certum_review_lane_seq');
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
                $table->unsignedTinyInteger('review_stream')->default(1);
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
                $table->unsignedBigInteger('mail_count')->default(0);
            });
        }

        if (! Schema::hasTable('certum_review_quarantine')) {
            Schema::create('certum_review_quarantine', function (Blueprint $table) {
                $table->char('fingerprint', 64)->charset('ascii')->primary();
                $table->char('source', 64)->charset('ascii');
                $table->unsignedBigInteger('local_order_id')->index();
                $table->unsignedBigInteger('upstream_order_id');
                $table->unsignedBigInteger('page_after')->nullable();
                $table->unsignedBigInteger('through')->nullable();
                $table->unsignedSmallInteger('item_index')->nullable();
                $table->unsignedBigInteger('upstream_order_seq')->nullable();
                $table->char('item_sha256', 64)->charset('ascii');
                $table->string('reason', 32);
                $table->dateTime('recorded_at', 6);
                $table->dateTime('resolved_at', 6)->nullable();
                $table->unsignedTinyInteger('review_stream')->default(1);
            });
        }

        if (! Schema::hasTable('certum_review_capabilities')) {
            Schema::create('certum_review_capabilities', function (Blueprint $table) {
                $table->char('source', 64)->charset('ascii');
                $table->unsignedBigInteger('upstream_order_id');
                $table->string('status', 24);
                $table->unsignedSmallInteger('failures')->default(0);
                $table->dateTime('retry_at', 6)->nullable();
                $table->dateTime('verified_at', 6)->nullable();
                $table->primary(['source', 'upstream_order_id']);
            });
        }

        if (! Schema::hasTable('certum_review_callback_slots')) {
            Schema::create('certum_review_callback_slots', function (Blueprint $table) {
                $table->char('slot', 64)->charset('ascii')->primary();
                $table->dateTime('next_at', 6);
            });
        }

        if (! Schema::hasTable('certum_review_source_aliases')) {
            Schema::create('certum_review_source_aliases', function (Blueprint $table) {
                $table->char('old_source', 64)->charset('ascii')->primary();
                $table->char('source', 64)->charset('ascii')->index();
            });
        }

        if (! Schema::hasTable('certum_review_source_changes')) {
            Schema::create('certum_review_source_changes', function (Blueprint $table) {
                $table->id();
                $table->char('old_source', 64)->charset('ascii');
                $table->char('new_source', 64)->charset('ascii');
                $table->string('actor');
                $table->char('fingerprint', 64)->charset('ascii');
                $table->string('result', 32);
                $table->json('counts');
                $table->dateTime('recorded_at', 6);
            });
        }

        if (! Schema::hasTable('certum_review_mail_readers')) {
            Schema::create('certum_review_mail_readers', function (Blueprint $table) {
                $table->char('reader', 64)->charset('ascii')->primary();
            });
        }
    }
};
