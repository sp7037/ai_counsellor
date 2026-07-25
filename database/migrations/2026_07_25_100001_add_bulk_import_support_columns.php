<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('courses')) {
            Schema::table('courses', function (Blueprint $table): void {
                if (! Schema::hasColumn('courses', 'course_code')) {
                    $table->string('course_code', 64)->nullable()->after('tenant_id');
                }
                if (! Schema::hasColumn('courses', 'short_name')) {
                    $table->string('short_name', 120)->nullable()->after('name');
                }
                if (! Schema::hasColumn('courses', 'publish_status')) {
                    $table->string('publish_status', 32)->nullable()->default('draft')->after('status');
                }
            });

            if (Schema::hasColumn('courses', 'course_code')) {
                Schema::table('courses', function (Blueprint $table): void {
                    $sm = Schema::getConnection()->getSchemaBuilder();
                    // Unique may already exist from a prior partial migrate.
                    try {
                        $table->unique(['tenant_id', 'course_code'], 'courses_tenant_course_code_unique');
                    } catch (\Throwable) {
                        // Index already present.
                    }
                });
            }
        }

        if (Schema::hasTable('institutions') && ! Schema::hasColumn('institutions', 'institution_code')) {
            Schema::table('institutions', function (Blueprint $table): void {
                $table->string('institution_code', 64)->nullable()->after('tenant_id');
                $table->unique(['tenant_id', 'institution_code'], 'institutions_tenant_code_unique');
            });
        }

        if (Schema::hasTable('locations') && ! Schema::hasColumn('locations', 'location_code')) {
            Schema::table('locations', function (Blueprint $table): void {
                $table->string('location_code', 64)->nullable()->after('tenant_id');
                $table->unique(['tenant_id', 'location_code'], 'locations_tenant_code_unique');
            });
        }

        if (Schema::hasTable('services') && ! Schema::hasColumn('services', 'service_code')) {
            Schema::table('services', function (Blueprint $table): void {
                $table->string('service_code', 64)->nullable()->after('tenant_id');
                $table->unique(['tenant_id', 'service_code'], 'services_tenant_code_unique');
            });
        }

        if (Schema::hasTable('tenants') && ! Schema::hasColumn('tenants', 'external_code')) {
            Schema::table('tenants', function (Blueprint $table): void {
                $table->string('external_code', 64)->nullable()->unique()->after('slug');
            });
        }

        if (Schema::hasTable('knowledge_fees')) {
            Schema::table('knowledge_fees', function (Blueprint $table): void {
                if (! Schema::hasColumn('knowledge_fees', 'fee_code')) {
                    $table->string('fee_code', 64)->nullable()->after('tenant_id');
                }
                if (! Schema::hasColumn('knowledge_fees', 'variant_label')) {
                    $table->string('variant_label', 160)->nullable()->after('label');
                }
                if (! Schema::hasColumn('knowledge_fees', 'billing_basis')) {
                    $table->string('billing_basis', 32)->nullable()->after('currency');
                }
            });
        }

        if (Schema::hasTable('knowledge_aliases') && ! Schema::hasColumn('knowledge_aliases', 'course_id')) {
            Schema::table('knowledge_aliases', function (Blueprint $table): void {
                $table->foreignId('course_id')->nullable()->after('knowledge_item_id')->constrained('courses')->nullOnDelete();
            });
        }

        if (Schema::hasTable('eligibility_rules')) {
            Schema::table('eligibility_rules', function (Blueprint $table): void {
                if (! Schema::hasColumn('eligibility_rules', 'eligibility_code')) {
                    $table->string('eligibility_code', 64)->nullable()->after('tenant_id');
                }
                if (! Schema::hasColumn('eligibility_rules', 'verification_notes')) {
                    $table->text('verification_notes')->nullable()->after('preferred_criteria');
                }
            });
        }

        if (Schema::hasTable('documents')) {
            Schema::table('documents', function (Blueprint $table): void {
                if (! Schema::hasColumn('documents', 'source_url')) {
                    $table->string('source_url', 2048)->nullable()->after('display_name');
                }
                if (! Schema::hasColumn('documents', 'document_code')) {
                    $table->string('document_code', 64)->nullable()->after('tenant_id');
                }
                if (! Schema::hasColumn('documents', 'course_id')) {
                    $table->foreignId('course_id')->nullable()->after('knowledge_item_id')->constrained('courses')->nullOnDelete();
                }
                if (! Schema::hasColumn('documents', 'document_type')) {
                    $table->string('document_type', 64)->nullable()->after('course_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('documents')) {
            Schema::table('documents', function (Blueprint $table): void {
                foreach (['document_type', 'course_id', 'document_code', 'source_url'] as $column) {
                    if (Schema::hasColumn('documents', $column)) {
                        if ($column === 'course_id') {
                            $table->dropConstrainedForeignId('course_id');
                        } else {
                            $table->dropColumn($column);
                        }
                    }
                }
            });
        }

        if (Schema::hasTable('eligibility_rules')) {
            Schema::table('eligibility_rules', function (Blueprint $table): void {
                foreach (['verification_notes', 'eligibility_code'] as $column) {
                    if (Schema::hasColumn('eligibility_rules', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('knowledge_aliases') && Schema::hasColumn('knowledge_aliases', 'course_id')) {
            Schema::table('knowledge_aliases', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('course_id');
            });
        }

        if (Schema::hasTable('knowledge_fees')) {
            Schema::table('knowledge_fees', function (Blueprint $table): void {
                foreach (['billing_basis', 'variant_label', 'fee_code'] as $column) {
                    if (Schema::hasColumn('knowledge_fees', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('tenants') && Schema::hasColumn('tenants', 'external_code')) {
            Schema::table('tenants', function (Blueprint $table): void {
                $table->dropUnique(['external_code']);
                $table->dropColumn('external_code');
            });
        }

        if (Schema::hasTable('services') && Schema::hasColumn('services', 'service_code')) {
            Schema::table('services', function (Blueprint $table): void {
                $table->dropUnique('services_tenant_code_unique');
                $table->dropColumn('service_code');
            });
        }

        if (Schema::hasTable('locations') && Schema::hasColumn('locations', 'location_code')) {
            Schema::table('locations', function (Blueprint $table): void {
                $table->dropUnique('locations_tenant_code_unique');
                $table->dropColumn('location_code');
            });
        }

        if (Schema::hasTable('institutions') && Schema::hasColumn('institutions', 'institution_code')) {
            Schema::table('institutions', function (Blueprint $table): void {
                $table->dropUnique('institutions_tenant_code_unique');
                $table->dropColumn('institution_code');
            });
        }

        if (Schema::hasTable('courses')) {
            Schema::table('courses', function (Blueprint $table): void {
                if (Schema::hasColumn('courses', 'course_code')) {
                    $table->dropUnique('courses_tenant_course_code_unique');
                }
                foreach (['publish_status', 'short_name', 'course_code'] as $column) {
                    if (Schema::hasColumn('courses', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
