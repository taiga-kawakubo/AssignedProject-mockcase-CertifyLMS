<?php

declare(strict_types=1);

// 管理者ダッシュボードの集計キャッシュの有効期間（秒）

return [
    'cache_ttl' => 300,
    'admin_kpi_cache_key' => 'adminKpi',
    'admin_completion_rate_cache_key' => 'completionRateByCertification',
];
