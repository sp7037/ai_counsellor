<?php

namespace App\Models;

use App\Enums\Tenancy\TenantSiteAccessAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantSiteAccessLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'tenant_site_id',
        'widget_key_id',
        'origin',
        'referer',
        'normalized_domain',
        'action',
        'reason',
        'ip',
        'user_agent',
        'request_path',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'action' => TenantSiteAccessAction::class,
            'created_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(TenantSite::class, 'tenant_site_id');
    }

    public function widgetKey(): BelongsTo
    {
        return $this->belongsTo(WidgetKey::class);
    }
}
