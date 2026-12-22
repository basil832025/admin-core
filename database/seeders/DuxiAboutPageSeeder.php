<?php

namespace Database\Seeders;

use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Pages;
use Illuminate\Database\Seeder;
use RuntimeException;

class DuxiAboutPageSeeder extends Seeder
{
    public function run(): void
    {
        $connection = (new Pages())->getConnection();
        $expected = app()->environment('local') ? 'duxi' : config('database.connections.mysql.database');

        if (config('project.name') !== 'duxi' || $connection->getDriverName() !== 'mysql'
            || ! $expected || $connection->getDatabaseName() !== $expected) {
            throw new RuntimeException('Check the DUXI project and MySQL database configuration.');
        }

        $connection->transaction(function (): void {
            $menu = Menu::where('slug', 'footer-menu')->where('is_active', true)->lockForUpdate()->firstOrFail();
            $items = MenuItem::where('menu_id', $menu->id);
            $shop = (clone $items)->where('parent_id', -1)->where('is_active', true)
                ->where('label->uk', 'Магазин')->firstOrFail();

            $page = Pages::firstOrCreate(['slug' => 'pro-nas'], [
                'status' => 'published',
                'title' => ['uk' => 'Про нас'],
                'meta_description' => ['uk' => 'SEVIA — незалежний магазин оригінальної нішевої та люксової парфумерії. Як ми відливаємо аромати з фірмових флаконів в атомайзери від 3 мл.'],
                'content' => ['uk' => <<<'HTML'
<h2>Про нашу парфумерію та розпив</h2>
<p>SEVIA — незалежний магазин оригінальної нішевої та люксової парфумерії. Ми пропонуємо можливість придбати аромати на розпив від 3 мл.</p>
<p>Парфумерія на розпив відливається нами безпосередньо з оригінальних фірмових флаконів у спеціальні атомайзери. Ми не змінюємо склад парфумерної рідини, не розбавляємо її та не додаємо сторонніх компонентів.</p>
<p>Процес розпиву здійснюється вручну з дотриманням вимог гігієни та належних умов зберігання.</p>
<p>Звертаємо увагу, що парфуми на розпив не є заводськими мініатюрами, пробниками або іншою продукцією, розфасованою безпосередньо виробником парфумерного бренду.</p>
<p>SEVIA не є виробником представленої парфумерії, офіційним представником або уповноваженим дистриб’ютором зазначених на сайті парфумерних брендів.</p>
<p>Назви брендів, торгові марки та зображення оригінальних флаконів використовуються з інформаційною метою для ідентифікації відповідної продукції та не означають наявності офіційного партнерства з правовласниками. Усі права на торгові марки належать їхнім відповідним власникам.</p>
<p>Наша мета — зробити світ оригінальної парфумерії доступнішим, надати можливість познайомитися з різними ароматами та допомогти кожному знайти саме свій.</p>
HTML],
            ]);

            if ($page->status !== 'published') {
                throw new RuntimeException('Publish the existing pro-nas page before adding it to the footer.');
            }

            MenuItem::firstOrCreate(['menu_id' => $menu->id, 'url' => '/pro-nas'], [
                'parent_id' => $shop->id,
                'label' => ['uk' => 'Про нас', 'ru' => 'О нас', 'en' => 'About us'],
                'link_type' => 'url',
                'is_active' => true,
                'auth_only' => false,
                'sort' => (clone $items)->where('parent_id', $shop->id)->max('sort') + 1,
            ]);
        });
    }
}
