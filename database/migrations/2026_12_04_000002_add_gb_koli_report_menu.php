<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('menus')) {
            return;
        }

        // Hanya menambah satu menu baru. Menu lain (nama, urutan, induk) tidak disentuh,
        // karena nama menu di produksi bisa sudah diubah lewat halaman Menu.
        $existing = DB::table('menus')
            ->where('slug', 'report-gb-koli')
            ->orWhere('route', 'admin.reports.gb-koli.index')
            ->first();

        if (!$existing) {
            $reportsMenuId = $this->reportsParentId();
            if ($reportsMenuId) {
                $sortOrder = DB::table('menus')
                    ->where('parent_id', $reportsMenuId)
                    ->where('route', 'admin.reports.stock-transfers.index')
                    ->value('sort_order');

                DB::table('menus')->insert([
                    'name' => 'Rincian Koli Gudang Besar',
                    'slug' => 'report-gb-koli',
                    'route' => 'admin.reports.gb-koli.index',
                    'icon' => 'fas fa-boxes',
                    'parent_id' => $reportsMenuId,
                    'sort_order' => $sortOrder ?? 1,
                    'is_active' => true,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]);
            }
        }

        if (!Schema::hasTable('roles') || !Schema::hasTable('permission_menu')) {
            return;
        }

        $menuId = DB::table('menus')
            ->where('slug', 'report-gb-koli')
            ->orWhere('route', 'admin.reports.gb-koli.index')
            ->value('id');
        if (!$menuId) {
            return;
        }

        $adminRoleIds = DB::table('roles')
            ->whereIn('slug', ['admin'])
            ->pluck('id');

        foreach ($adminRoleIds as $roleId) {
            $exists = DB::table('permission_menu')
                ->where('role_id', $roleId)
                ->where('menu_id', $menuId)
                ->exists();
            if ($exists) {
                continue;
            }
            DB::table('permission_menu')->insert([
                'role_id' => $roleId,
                'menu_id' => $menuId,
                'can_view' => true,
                'can_create' => true,
                'can_update' => true,
                'can_delete' => true,
                'updated_at' => now(),
                'created_at' => now(),
            ]);
        }
    }

    /**
     * Induk menu Laporan: cari lewat slug, lalu lewat induk menu laporan lain (route tidak berubah
     * walau nama/slug menu diganti di produksi).
     */
    private function reportsParentId(): ?int
    {
        $id = DB::table('menus')->where('slug', 'reports')->whereNull('parent_id')->value('id');
        if ($id) {
            return (int) $id;
        }

        foreach (['admin.reports.stock-transfers.index', 'admin.reports.low-stock.index', 'admin.reports.stock-opname.index'] as $route) {
            $parentId = DB::table('menus')->where('route', $route)->whereNotNull('parent_id')->value('parent_id');
            if ($parentId) {
                return (int) $parentId;
            }
        }

        return null;
    }

    public function down(): void
    {
        if (!Schema::hasTable('menus')) {
            return;
        }

        $menuId = DB::table('menus')->where('slug', 'report-gb-koli')->value('id');
        if ($menuId && Schema::hasTable('permission_menu')) {
            DB::table('permission_menu')->where('menu_id', $menuId)->delete();
        }

        DB::table('menus')->where('slug', 'report-gb-koli')->delete();
    }
};
