<?php

use App\Models\GroupMenuAccess;
use App\Models\Menu;
use App\Models\UserGroup;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Menu Schedule > Generate Kanban (generate per CO).
     *
     * Aksesnya mengikuti Schedule Verification, yang digantikannya conveyor demi
     * conveyor. Super Admin dan Admin selalu mendapat akses penuh: Generate dan Batal
     * hanya untuk mereka (GenerateKanbanService), dan grup Admin belum tentu punya
     * akses ke Verification. User lain yang punya akses hanya bisa melihat.
     *
     * Pada instalasi baru menu induk Schedule belum ada saat migrasi berjalan;
     * MenuSeeder yang membuatnya.
     */
    public function up(): void
    {
        $scheduleMenu = Menu::where('code', 'schedule')->first();
        $menu = Menu::where('code', 'generate_kanban')->first();

        if (!$menu) {
            if (!$scheduleMenu) {
                return;
            }

            $menu = Menu::create([
                'code'      => 'generate_kanban',
                'name'      => 'Generate Kanban',
                'url'       => '/schedule/generate-kanban',
                'icon'      => 'fa-solid fa-layer-group',
                'parent_id' => $scheduleMenu->id,
                'order'     => (Menu::where('parent_id', $scheduleMenu->id)->max('order') ?? 0) + 1,
                'is_active' => true,
            ]);
        }

        $verifikasi = Menu::where('code', 'schedule_verification')->first();

        if ($verifikasi) {
            foreach (GroupMenuAccess::where('menu_id', $verifikasi->id)->get() as $access) {
                GroupMenuAccess::firstOrCreate(
                    ['group_id' => $access->group_id, 'menu_id' => $menu->id],
                    [
                        'can_create' => $access->can_create,
                        'can_read'   => $access->can_read,
                        'can_update' => $access->can_update,
                        'can_delete' => $access->can_delete,
                    ]
                );
            }
        }

        foreach (UserGroup::whereIn('name', ['Super Admin', 'Admin'])->pluck('id') as $groupId) {
            GroupMenuAccess::updateOrCreate(
                ['group_id' => $groupId, 'menu_id' => $menu->id],
                ['can_create' => true, 'can_read' => true, 'can_update' => true, 'can_delete' => true]
            );
        }
    }

    public function down(): void
    {
        $menu = Menu::where('code', 'generate_kanban')->first();

        if ($menu) {
            GroupMenuAccess::where('menu_id', $menu->id)->delete();
            $menu->delete();
        }
    }
};
