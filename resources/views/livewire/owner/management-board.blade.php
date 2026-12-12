<?php

use App\Enums\Station;
use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BilliardTable;
use App\Models\InventoryItem;
use App\Models\MenuCategory;
use App\Models\MenuIngredient;
use App\Models\MenuItem;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Shift;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    public function boot(): void
    {
        abort_unless(auth()->user()?->hasRole('owner'), 403);
    }

    #[Url(as: 'tab')]
    public string $activeTab = 'menu';

    public bool $showArchived = false;

    public string $search = '';

    public ?string $flashBanner = null;

    public string $flashType = 'success';

    // 1. Payment & QR Settings
    public string $gcashAccountName = '';

    public string $gcashAccountNumber = '';

    public string $gcashInstructions = '';

    /** @var list<array<string, mixed>> */
    public array $paymentChannels = [];

    /** @var array<int, mixed> */
    public array $paymentQrUploads = [];

    public string $newChannelLabel = '';

    public string $newChannelAccountName = '';

    public string $newChannelAccountNumber = '';

    public string $newChannelInstructions = '';

    public mixed $newChannelQrUpload = null;

    // 2. Billiard Tables
    /** @var array<int, string> */
    public array $tableRates = [];

    /** @var array<int, string> */
    public array $tablePeakRates = [];

    /** @var array<int, bool> */
    public array $tableActive = [];

    /** @var array<int, mixed> */
    public array $tablePhotoUploads = [];

    // 3. Menu & Recipes
    public ?int $editingMenuItemId = null;

    public int|string $menuCategoryId = '';

    public string $menuName = '';

    public string $menuPrice = '';

    public string $menuDescription = '';

    public string $menuDrinkTemp = '';

    public bool $menuIsActive = true;

    public bool $menuIsBucketEligible = false;

    public string $menuBucketDiscount = '0.00';

    /** @var list<array{inventory_item_id: int|string, quantity: string}> */
    public array $recipeRows = [];

    // 4. Inventory Adjustment / Add
    public string $invName = '';

    public string $invStation = 'kitchen';

    public string $invItemType = 'ingredient';

    public string $invFilter = 'all';

    public string $menuFilter = 'all';

    /** @var list<string> */
    public array $invCategoryTags = [];

    public string $invUnit = 'kg';

    public string $invStockQty = '0';

    public string $invMinQty = '1';

    public string $invUnitCost = '';

    public string $invExpiresAt = '';

    /** @var array<int, string> */
    public array $adjustQty = [];

    /** @var array<int, string> */
    public array $expiryDates = [];

    // 5. Staff Accounts
    public string $staffName = '';

    public string $staffUsername = '';

    public string $staffEmail = '';

    public string $staffRole = 'cashier';

    public string $staffPassword = '';

    public function mount(): void
    {
        $this->gcashAccountName = (string) Setting::getValue('gcash_account_name', 'Hub 97 Billiards & Restobar');
        $this->gcashAccountNumber = (string) Setting::getValue('gcash_account_number', '0917 555 0097');
        $this->gcashInstructions = (string) Setting::getValue('gcash_instructions', '');
        $this->paymentChannels = Setting::paymentChannels();

        $this->loadTableState();

        $firstCat = MenuCategory::query()->orderBy('sort_order')->value('id');
        $this->menuCategoryId = $firstCat ? (int) $firstCat : '';
        $this->resetMenuForm();
    }

    public function saveGcashSettings(): void
    {
        $this->validate([
            'gcashAccountName' => ['required', 'string', 'max:120'],
            'gcashAccountNumber' => ['required', 'string', 'max:40'],
            'gcashInstructions' => ['nullable', 'string', 'max:400'],
        ]);

        Setting::setValue('gcash_account_name', trim($this->gcashAccountName));
        Setting::setValue('gcash_account_number', trim($this->gcashAccountNumber));
        Setting::setValue('gcash_instructions', trim($this->gcashInstructions));

        $channels = Setting::paymentChannels();
        foreach ($channels as $idx => $ch) {
            if (($ch['id'] ?? '') === 'gcash' || $idx === 0) {
                $channels[$idx]['account_name'] = trim($this->gcashAccountName);
                $channels[$idx]['account_number'] = trim($this->gcashAccountNumber);
                $channels[$idx]['instructions'] = trim($this->gcashInstructions);
                break;
            }
        }
        Setting::savePaymentChannels($channels);
        $this->paymentChannels = Setting::paymentChannels();

        AuditLog::record('Settings', 'gcash_updated', "Updated GCash settings ({$this->gcashAccountName} / {$this->gcashAccountNumber}).");

        $this->flashType = 'success';
        $this->flashBanner = 'Updated GCash account settings.';
    }

    public function savePaymentChannel(int $index): void
    {
        if (! isset($this->paymentChannels[$index])) {
            return;
        }

        $this->validate([
            "paymentChannels.{$index}.label" => ['required', 'string', 'max:60'],
            "paymentChannels.{$index}.account_name" => ['required', 'string', 'max:120'],
            "paymentChannels.{$index}.account_number" => ['nullable', 'string', 'max:60'],
            "paymentChannels.{$index}.instructions" => ['nullable', 'string', 'max:400'],
        ]);

        if (isset($this->paymentQrUploads[$index]) && $this->paymentQrUploads[$index]) {
            $this->validate([
                "paymentQrUploads.{$index}" => ['image', 'max:4096'],
            ]);

            $oldPath = $this->paymentChannels[$index]['qr_path'] ?? null;
            if (is_string($oldPath) && $oldPath !== '') {
                Storage::disk('public')->delete($oldPath);
            }

            $this->paymentChannels[$index]['qr_path'] = $this->paymentQrUploads[$index]->store('payment-qrs', 'public');
            unset($this->paymentQrUploads[$index]);
        }

        Setting::savePaymentChannels($this->paymentChannels);
        $this->paymentChannels = Setting::paymentChannels();
        $this->gcashAccountName = (string) Setting::getValue('gcash_account_name', $this->gcashAccountName);
        $this->gcashAccountNumber = (string) Setting::getValue('gcash_account_number', $this->gcashAccountNumber);
        $this->gcashInstructions = (string) Setting::getValue('gcash_instructions', $this->gcashInstructions);

        $label = $this->paymentChannels[$index]['label'] ?? 'Payment Method';
        AuditLog::record('Settings', 'payment_channel_updated', "Updated {$label} payment & QR settings.");

        $this->flashType = 'success';
        $this->flashBanner = "Saved {$label} payment & QR settings.";
    }

    public function removePaymentChannelQr(int $index): void
    {
        if (! isset($this->paymentChannels[$index])) {
            return;
        }

        $oldPath = $this->paymentChannels[$index]['qr_path'] ?? null;
        if (is_string($oldPath) && $oldPath !== '') {
            Storage::disk('public')->delete($oldPath);
        }

        $this->paymentChannels[$index]['qr_path'] = null;
        Setting::savePaymentChannels($this->paymentChannels);
        $this->paymentChannels = Setting::paymentChannels();

        $this->flashType = 'success';
        $this->flashBanner = 'Removed QR code image.';
    }

    public function addPaymentChannel(): void
    {
        $this->validate([
            'newChannelLabel' => ['required', 'string', 'max:60'],
            'newChannelAccountName' => ['required', 'string', 'max:120'],
            'newChannelAccountNumber' => ['nullable', 'string', 'max:60'],
            'newChannelInstructions' => ['nullable', 'string', 'max:400'],
            'newChannelQrUpload' => ['nullable', 'image', 'max:4096'],
        ]);

        $qrPath = null;
        if ($this->newChannelQrUpload) {
            $qrPath = $this->newChannelQrUpload->store('payment-qrs', 'public');
        }

        $label = trim($this->newChannelLabel);
        $this->paymentChannels[] = [
            'id' => \Illuminate\Support\Str::slug($label).'-'.substr(uniqid(), -4),
            'label' => $label,
            'account_name' => trim($this->newChannelAccountName),
            'account_number' => trim($this->newChannelAccountNumber),
            'instructions' => trim($this->newChannelInstructions),
            'qr_path' => $qrPath,
            'is_active' => true,
        ];

        Setting::savePaymentChannels($this->paymentChannels);
        $this->paymentChannels = Setting::paymentChannels();

        AuditLog::record('Settings', 'payment_channel_added', "Added payment channel {$label}.");

        $this->newChannelLabel = '';
        $this->newChannelAccountName = '';
        $this->newChannelAccountNumber = '';
        $this->newChannelInstructions = '';
        $this->newChannelQrUpload = null;

        $this->flashType = 'success';
        $this->flashBanner = "Added {$label} payment channel.";
    }

    public function removePaymentChannel(int $index): void
    {
        if (count($this->paymentChannels) <= 1 || ! isset($this->paymentChannels[$index])) {
            $this->flashType = 'error';
            $this->flashBanner = 'At least one payment channel must remain.';

            return;
        }

        $label = $this->paymentChannels[$index]['label'] ?? 'Payment channel';
        $oldPath = $this->paymentChannels[$index]['qr_path'] ?? null;
        if (is_string($oldPath) && $oldPath !== '') {
            Storage::disk('public')->delete($oldPath);
        }

        unset($this->paymentChannels[$index]);
        Setting::savePaymentChannels($this->paymentChannels);
        $this->paymentChannels = Setting::paymentChannels();

        AuditLog::record('Settings', 'payment_channel_removed', "Removed payment channel {$label}.");

        $this->flashType = 'success';
        $this->flashBanner = "Removed {$label}.";
    }

    public function saveTable(int $tableId): void
    {
        $table = BilliardTable::query()->findOrFail($tableId);
        $rate = round((float) ($this->tableRates[$tableId] ?? $table->hourly_rate), 2);
        $peakRaw = trim((string) ($this->tablePeakRates[$tableId] ?? ''));
        $peakRate = $peakRaw !== '' ? max(1.0, round((float) $peakRaw, 2)) : null;
        $active = (bool) ($this->tableActive[$tableId] ?? true);

        $update = [
            'hourly_rate' => max(1.0, $rate),
            'peak_hourly_rate' => $peakRate,
            'is_active' => $active,
        ];

        if (isset($this->tablePhotoUploads[$tableId]) && $this->tablePhotoUploads[$tableId]) {
            $this->validate([
                "tablePhotoUploads.{$tableId}" => ['image', 'max:4096'],
            ]);
            if ($table->photo_path) {
                Storage::disk('public')->delete($table->photo_path);
            }
            $update['photo_path'] = $this->tablePhotoUploads[$tableId]->store('tables', 'public');
            unset($this->tablePhotoUploads[$tableId]);
        }

        $table->update($update);
        $this->loadTableState();

        AuditLog::record('Tables', 'table_updated', "Updated {$table->name} rate to ₱".number_format((float) $table->hourly_rate, 2).'/hr.', $table);

        $this->flashType = 'success';
        $this->flashBanner = "Updated {$table->name} (₱".number_format((float) $table->hourly_rate, 2).'/hr).';
    }

    public function editMenuItem(int $menuItemId): void
    {
        $item = MenuItem::query()->with('menuIngredients')->findOrFail($menuItemId);
        $this->editingMenuItemId = $item->id;
        $this->menuCategoryId = $item->menu_category_id;
        $this->menuName = $item->name;
        $this->menuPrice = (string) $item->price;
        $this->menuDescription = (string) ($item->description ?? '');
        $this->menuDrinkTemp = (string) ($item->drink_temp ?? '');
        $this->menuIsActive = $item->is_active;
        $this->menuIsBucketEligible = (bool) $item->is_bucket_eligible;
        $this->menuBucketDiscount = number_format((float) ($item->bucket_discount ?? 0), 2, '.', '');

        $this->recipeRows = $item->menuIngredients->map(fn (MenuIngredient $mi) => [
            'inventory_item_id' => $mi->inventory_item_id,
            'quantity' => (string) $mi->quantity,
        ])->values()->all();
    }

    public function resetMenuForm(): void
    {
        $this->editingMenuItemId = null;
        $this->menuName = '';
        $this->menuPrice = '';
        $this->menuDescription = '';
        $this->menuDrinkTemp = '';
        $this->menuIsActive = true;
        $this->menuIsBucketEligible = false;
        $this->menuBucketDiscount = '0.00';
        $this->recipeRows = [];
    }

    private function selectedMenuCategory(): ?MenuCategory
    {
        return $this->menuCategoryId !== ''
            ? MenuCategory::query()->find((int) $this->menuCategoryId)
            : null;
    }

    private function isAlcoholicMenuCategory(?MenuCategory $category): bool
    {
        if ($category === null) {
            return false;
        }

        $name = strtolower($category->name);

        return str_contains($name, 'alcohol') && ! str_contains($name, 'non-alcohol');
    }

    private function firstIngredientIdForCategory(): ?int
    {
        $category = $this->selectedMenuCategory();
        $items = InventoryItem::query()
            ->where('is_archived', false)
            ->when($category !== null, fn ($q) => $q->where('station', $category->station->value))
            ->orderBy('name')
            ->get();

        if ($category !== null) {
            $items = $items->filter(fn (InventoryItem $inv) => $inv->belongsToMenuCategory($category))->values();
        }

        return $items->first()?->id;
    }

    public function updatedMenuCategoryId(): void
    {
        $category = $this->selectedMenuCategory();
        if ($this->isAlcoholicMenuCategory($category)) {
            $this->recipeRows = [];

            return;
        }

        $items = InventoryItem::query()
            ->where('is_archived', false)
            ->when($category !== null, fn ($q) => $q->where('station', $category->station->value))
            ->orderBy('name')
            ->get();

        if ($category !== null) {
            $items = $items->filter(fn (InventoryItem $inv) => $inv->belongsToMenuCategory($category))->values();
        }

        $validIds = $items->pluck('id')->map(fn ($id) => (int) $id)->all();

        foreach ($this->recipeRows as $idx => $row) {
            if (! in_array((int) ($row['inventory_item_id'] ?? 0), $validIds, true)) {
                $this->recipeRows[$idx]['inventory_item_id'] = '';
            }
        }
    }

    public function addRecipeRow(): void
    {
        $this->recipeRows[] = ['inventory_item_id' => '', 'quantity' => ''];
    }

    public function removeRecipeRow(int $idx): void
    {
        unset($this->recipeRows[$idx]);
        $this->recipeRows = array_values($this->recipeRows);
    }

    public function saveMenuItem(): void
    {
        $validated = $this->validate([
            'menuCategoryId' => ['required', 'exists:menu_categories,id'],
            'menuName' => ['required', 'string', 'max:120'],
            'menuPrice' => ['required', 'numeric', 'min:1'],
            'menuDescription' => ['nullable', 'string', 'max:255'],
            'menuBucketDiscount' => $this->menuIsBucketEligible ? ['required', 'numeric', 'min:0'] : ['nullable', 'numeric', 'min:0'],
        ]);

        $cleanRecipes = [];
        foreach ($this->recipeRows as $row) {
            $invId = (int) ($row['inventory_item_id'] ?? 0);
            $qty = round((float) ($row['quantity'] ?? 0), 3);
            if ($invId > 0 && $qty > 0) {
                $cleanRecipes[$invId] = round(($cleanRecipes[$invId] ?? 0) + $qty, 3);
            }
        }

        $isEdit = $this->editingMenuItemId !== null;

        $savedItem = DB::transaction(function () use ($validated, $cleanRecipes): MenuItem {
            if ($this->editingMenuItemId !== null) {
                $item = MenuItem::query()->findOrFail($this->editingMenuItemId);
                $item->update([
                    'menu_category_id' => (int) $validated['menuCategoryId'],
                    'name' => trim($validated['menuName']),
                    'price' => round((float) $validated['menuPrice'], 2),
                    'description' => trim((string) ($validated['menuDescription'] ?? '')) ?: null,
                    'drink_temp' => $this->menuDrinkTemp !== '' ? $this->menuDrinkTemp : null,
                    'is_active' => $this->menuIsActive,
                    'is_bucket_eligible' => $this->menuIsBucketEligible,
                    'bucket_discount' => $this->menuIsBucketEligible ? round((float) ($this->menuBucketDiscount ?: 0), 2) : 0.00,
                ]);
            } else {
                $item = MenuItem::query()->create([
                    'menu_category_id' => (int) $validated['menuCategoryId'],
                    'name' => trim($validated['menuName']),
                    'price' => round((float) $validated['menuPrice'], 2),
                    'description' => trim((string) ($validated['menuDescription'] ?? '')) ?: null,
                    'drink_temp' => $this->menuDrinkTemp !== '' ? $this->menuDrinkTemp : null,
                    'is_active' => $this->menuIsActive,
                    'is_bucket_eligible' => $this->menuIsBucketEligible,
                    'bucket_discount' => $this->menuIsBucketEligible ? round((float) ($this->menuBucketDiscount ?: 0), 2) : 0.00,
                    'sort_order' => ((int) MenuItem::query()->where('menu_category_id', (int) $validated['menuCategoryId'])->max('sort_order')) + 1,
                ]);
            }

            $item->menuIngredients()->delete();
            foreach ($cleanRecipes as $invId => $qty) {
                $item->menuIngredients()->create([
                    'inventory_item_id' => $invId,
                    'quantity' => $qty,
                ]);
            }

            return $item;
        });

        AuditLog::record('Menu', $isEdit ? 'menu_updated' : 'menu_created', ($isEdit ? 'Updated' : 'Created')." menu item \"{$savedItem->name}\" (₱{$savedItem->price}).", $savedItem);

        $this->resetMenuForm();
        $this->flashType = 'success';
        $this->flashBanner = "Saved menu item \"{$savedItem->name}\" with ".count($cleanRecipes).' recipe ingredient(s).';
    }

    public function toggleArchiveMenuItem(int $menuItemId): void
    {
        $item = MenuItem::query()->findOrFail($menuItemId);
        $next = ! $item->is_archived;
        $item->update(['is_archived' => $next]);

        AuditLog::record('Menu', $next ? 'menu_archived' : 'menu_restored', ($next ? 'Archived' : 'Restored')." menu item \"{$item->name}\".", $item);

        $this->flashType = $next ? 'warning' : 'success';
        $this->flashBanner = ($next ? 'Archived' : 'Restored')." menu item \"{$item->name}\".";
    }

    public function updatedInvStation(): void
    {
        $this->invCategoryTags = [];
    }

    public function createInventoryItem(): void
    {
        $validated = $this->validate([
            'invName' => ['required', 'string', 'max:120', 'unique:inventory_items,name'],
            'invStation' => ['required', 'in:bar,kitchen'],
            'invItemType' => ['required', 'in:ingredient,equipment,supply'],
            'invCategoryTags' => ['nullable', 'array'],
            'invUnit' => ['required', 'string', 'max:20'],
            'invStockQty' => ['required', 'numeric', 'min:0'],
            'invMinQty' => ['required', 'numeric', 'min:0'],
            'invUnitCost' => ['nullable', 'numeric', 'min:0'],
            'invExpiresAt' => ['nullable', 'date'],
        ]);

        $cleanTags = $validated['invItemType'] === 'ingredient'
            ? array_values(array_unique(array_filter(
                array_map('strval', $validated['invCategoryTags'] ?? []),
                fn (string $tag): bool => trim($tag) !== '',
            )))
            : [];

        $item = DB::transaction(function () use ($validated, $cleanTags): InventoryItem {
            $qty = round((float) $validated['invStockQty'], 3);
            $item = InventoryItem::query()->create([
                'name' => trim($validated['invName']),
                'station' => Station::from($validated['invStation']),
                'item_type' => $validated['invItemType'],
                'category_tags' => $cleanTags !== [] ? $cleanTags : null,
                'unit' => trim($validated['invUnit']),
                'stock_qty' => $qty,
                'min_qty' => round((float) $validated['invMinQty'], 3),
                'unit_cost' => $validated['invUnitCost'] !== '' && $validated['invUnitCost'] !== null ? round((float) $validated['invUnitCost'], 2) : null,
                'expires_at' => $validated['invExpiresAt'] !== '' && $validated['invExpiresAt'] !== null ? $validated['invExpiresAt'] : null,
            ]);

            if ($qty > 0) {
                StockMovement::query()->create([
                    'inventory_item_id' => $item->id,
                    'type' => StockMovementType::Adjustment,
                    'quantity' => $qty,
                    'balance_after' => $qty,
                    'shift_date' => Shift::today()->toDateString(),
                    'user_id' => auth()->id(),
                    'notes' => 'Owner added inventory item',
                ]);
            }

            return $item;
        });

        AuditLog::record('Inventory', 'inventory_created', "Added inventory item \"{$item->name}\" ({$item->formattedQty()} {$item->unit}).", $item);

        $this->invName = '';
        $this->invStockQty = '0';
        $this->invUnitCost = '';
        $this->invExpiresAt = '';
        $this->flashType = 'success';
        $this->flashBanner = "Added inventory item \"{$item->name}\".";
    }

    public function saveInventoryExpiry(int $inventoryItemId): void
    {
        $item = InventoryItem::query()->findOrFail($inventoryItemId);
        $raw = trim((string) ($this->expiryDates[$inventoryItemId] ?? ''));
        $item->update(['expires_at' => $raw !== '' ? $raw : null]);

        AuditLog::record('Inventory', 'expiry_updated', "Updated expiry date for \"{$item->name}\" to " . ($raw !== '' ? $raw : 'None') . '.', $item);
        $this->flashType = 'success';
        $this->flashBanner = "Updated expiry date for \"{$item->name}\".";
    }

    public function applyStockAdjustment(int $inventoryItemId): void
    {
        $delta = round((float) ($this->adjustQty[$inventoryItemId] ?? 0), 3);
        if (abs($delta) < 1e-6) {
            return;
        }

        $item = DB::transaction(function () use ($inventoryItemId, $delta): InventoryItem {
            /** @var InventoryItem $item */
            $item = InventoryItem::query()->lockForUpdate()->findOrFail($inventoryItemId);
            $next = max(0.0, round((float) $item->stock_qty + $delta, 3));
            $actualDelta = round($next - (float) $item->stock_qty, 3);

            $item->update(['stock_qty' => $next]);

            StockMovement::query()->create([
                'inventory_item_id' => $item->id,
                'type' => StockMovementType::Adjustment,
                'quantity' => $actualDelta,
                'balance_after' => $next,
                'shift_date' => Shift::today()->toDateString(),
                'user_id' => auth()->id(),
                'notes' => 'Owner stock adjustment',
            ]);

            return $item;
        });

        AuditLog::record('Inventory', 'stock_adjusted', "Adjusted {$item->name} by {$delta} {$item->unit} (new balance: {$item->formattedQty()} {$item->unit}).", $item);

        unset($this->adjustQty[$inventoryItemId]);
        $this->flashType = 'success';
        $this->flashBanner = "Updated {$item->name} balance to {$item->formattedQty()} {$item->unit}.";
    }

    public function toggleArchiveInventoryItem(int $inventoryItemId): void
    {
        $item = InventoryItem::query()->findOrFail($inventoryItemId);
        $next = ! $item->is_archived;
        $item->update(['is_archived' => $next]);

        AuditLog::record('Inventory', $next ? 'inventory_archived' : 'inventory_restored', ($next ? 'Archived' : 'Restored')." inventory item \"{$item->name}\".", $item);

        $this->flashType = $next ? 'warning' : 'success';
        $this->flashBanner = ($next ? 'Archived' : 'Restored')." inventory item \"{$item->name}\".";
    }

    public function createStaffUser(): void
    {
        $validated = $this->validate([
            'staffName' => ['required', 'string', 'max:120'],
            'staffUsername' => ['required', 'string', 'max:50', 'alpha_dash', 'unique:users,username'],
            'staffEmail' => ['required', 'email', 'max:160', 'unique:users,email'],
            'staffRole' => ['required', Rule::in(array_map(fn (UserRole $r) => $r->value, UserRole::cases()))],
            'staffPassword' => ['required', 'string', 'min:6'],
        ]);

        $user = User::query()->create([
            'name' => trim($validated['staffName']),
            'username' => strtolower(trim($validated['staffUsername'])),
            'email' => strtolower(trim($validated['staffEmail'])),
            'role' => UserRole::from($validated['staffRole']),
            'password' => $validated['staffPassword'],
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        AuditLog::record('Staff', 'staff_created', "Created {$user->role->label()} account \"{$user->username}\".", $user);

        $this->staffName = '';
        $this->staffUsername = '';
        $this->staffEmail = '';
        $this->staffPassword = '';
        $this->flashType = 'success';
        $this->flashBanner = "Created staff account \"{$user->username}\".";
    }

    public function toggleStaffActive(int $userId): void
    {
        if ($userId === auth()->id()) {
            return;
        }

        $user = User::query()->findOrFail($userId);
        $user->update(['is_active' => ! $user->is_active]);

        $archived = ! $user->is_active;
        AuditLog::record('Staff', $archived ? 'staff_archived' : 'staff_restored', ($archived ? 'Archived' : 'Restored')." staff account \"{$user->username}\".", $user);

        $this->flashType = $archived ? 'warning' : 'success';
        $this->flashBanner = ($archived ? 'Archived' : 'Restored')." account {$user->username}.";
    }

    private function loadTableState(): void
    {
        foreach (BilliardTable::query()->orderBy('sort_order')->get() as $t) {
            $this->tableRates[$t->id] = (string) $t->hourly_rate;
            $this->tablePeakRates[$t->id] = $t->peak_hourly_rate !== null ? (string) $t->peak_hourly_rate : '';
            $this->tableActive[$t->id] = (bool) $t->is_active;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $needle = mb_strtolower(trim($this->search));

        $tables = BilliardTable::query()->orderBy('sort_order')->get();
        $menuItems = MenuItem::query()
            ->with(['category', 'menuIngredients.inventoryItem'])
            ->where('is_archived', $this->showArchived)
            ->orderBy('menu_category_id')
            ->orderBy('sort_order')
            ->get();
        $inventoryItems = InventoryItem::query()
            ->where('is_archived', $this->showArchived)
            ->orderBy('station')
            ->orderBy('name')
            ->get();
        $staffUsers = User::query()->orderBy('role')->orderBy('name')->get();

        if ($needle !== '') {
            $tables = $tables->filter(fn (BilliardTable $t) => str_contains(mb_strtolower($t->name.' '.$t->type->label()), $needle))->values();
            $menuItems = $menuItems->filter(fn (MenuItem $m) => str_contains(mb_strtolower($m->name.' '.($m->category?->name ?? '')), $needle))->values();
            $inventoryItems = $inventoryItems->filter(fn (InventoryItem $i) => str_contains(mb_strtolower($i->name.' '.$i->station->label()), $needle))->values();
            $staffUsers = $staffUsers->filter(fn (User $u) => str_contains(mb_strtolower($u->name.' '.$u->username.' '.$u->email.' '.$u->role->label()), $needle))->values();
        }

        $categories = MenuCategory::query()->orderBy('sort_order')->get();
        $selectedCategory = $categories->firstWhere('id', (int) $this->menuCategoryId);
        $isAlcoholicMenuCategory = $this->isAlcoholicMenuCategory($selectedCategory);

        $recipeIngredients = InventoryItem::query()
            ->where('is_archived', false)
            ->when($selectedCategory !== null, fn ($q) => $q->where('station', $selectedCategory->station->value))
            ->orderBy('name')
            ->get();

        if ($selectedCategory !== null) {
            $recipeIngredients = $recipeIngredients->filter(fn (InventoryItem $inv) => $inv->belongsToMenuCategory($selectedCategory))->values();
        }

        $invCounts = [
            'all' => $inventoryItems->count(),
            'kitchen_raw' => $inventoryItems->filter(fn (InventoryItem $i) => $i->station === Station::Kitchen && ($i->item_type ?? 'ingredient') === 'ingredient')->count(),
            'bar_raw' => $inventoryItems->filter(fn (InventoryItem $i) => $i->station === Station::Bar && ($i->item_type ?? 'ingredient') === 'ingredient')->count(),
            'billiards_equipment' => $inventoryItems->filter(fn (InventoryItem $i) => ($i->item_type ?? 'ingredient') === 'equipment')->count(),
            'supplies' => $inventoryItems->filter(fn (InventoryItem $i) => ($i->item_type ?? 'ingredient') === 'supply')->count(),
        ];

        $inventoryItems = match ($this->invFilter) {
            'kitchen_raw' => $inventoryItems->filter(fn (InventoryItem $i) => $i->station === Station::Kitchen && ($i->item_type ?? 'ingredient') === 'ingredient')->values(),
            'bar_raw' => $inventoryItems->filter(fn (InventoryItem $i) => $i->station === Station::Bar && ($i->item_type ?? 'ingredient') === 'ingredient')->values(),
            'billiards_equipment' => $inventoryItems->filter(fn (InventoryItem $i) => ($i->item_type ?? 'ingredient') === 'equipment')->values(),
            'supplies' => $inventoryItems->filter(fn (InventoryItem $i) => ($i->item_type ?? 'ingredient') === 'supply')->values(),
            default => $inventoryItems,
        };

        $menuCounts = [
            'all' => $menuItems->count(),
            'kitchen' => $menuItems->filter(fn (MenuItem $m) => $m->category?->station === Station::Kitchen)->count(),
            'bar' => $menuItems->filter(fn (MenuItem $m) => $m->category?->station === Station::Bar)->count(),
            'bucket' => $menuItems->filter(fn (MenuItem $m) => (bool) $m->is_bucket_eligible)->count(),
        ];
        foreach ($categories as $cat) {
            $menuCounts['cat_'.$cat->id] = $menuItems->where('menu_category_id', $cat->id)->count();
        }

        if ($this->menuFilter === 'kitchen') {
            $menuItems = $menuItems->filter(fn (MenuItem $m) => $m->category?->station === Station::Kitchen)->values();
        } elseif ($this->menuFilter === 'bar') {
            $menuItems = $menuItems->filter(fn (MenuItem $m) => $m->category?->station === Station::Bar)->values();
        } elseif ($this->menuFilter === 'bucket') {
            $menuItems = $menuItems->filter(fn (MenuItem $m) => (bool) $m->is_bucket_eligible)->values();
        } elseif (str_starts_with($this->menuFilter, 'cat_')) {
            $catId = (int) substr($this->menuFilter, 4);
            $menuItems = $menuItems->where('menu_category_id', $catId)->values();
        }

        return [
            'tables' => $tables,
            'categories' => $categories,
            'isAlcoholicMenuCategory' => $isAlcoholicMenuCategory,
            'menuItems' => $menuItems,
            'menuCounts' => $menuCounts,
            'inventoryItems' => $inventoryItems,
            'invCounts' => $invCounts,
            'recipeIngredients' => $recipeIngredients,
            'staffUsers' => $staffUsers,
        ];
    }
}; ?>

<div
    x-data="{
        confirmModal: {
            open: false,
            title: '',
            message: '',
            confirmLabel: '',
            method: '',
            id: null,
            isRestore: false
        },
        askConfirm(title, message, confirmLabel, method, id, isRestore = false) {
            this.confirmModal = { open: true, title, message, confirmLabel, method, id, isRestore };
        },
        runConfirm() {
            if (this.confirmModal.method && this.confirmModal.id !== null) {
                $wire.call(this.confirmModal.method, this.confirmModal.id);
            }
            this.confirmModal.open = false;
        }
    }"
    class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8"
>
    <x-flash-banner :message="$flashBanner" :type="$flashType" />

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            @foreach ([
                'menu' => 'Menu & Recipes',
                'inventory' => 'Inventory',
                'tables' => 'Tables & Photos',
                'gcash' => 'Payment & QR Settings',
                'staff' => 'Staff Accounts',
            ] as $tabKey => $tabLabel)
                <button
                    type="button"
                    wire:click="$set('activeTab', '{{ $tabKey }}')"
                    @class([
                        'touch-manipulation rounded-lg px-3.5 py-2 text-xs font-semibold transition',
                        'bg-forest text-white shadow-sm' => $activeTab === $tabKey,
                        'border border-sage bg-white text-charcoal hover:border-pine' => $activeTab !== $tabKey,
                    ])
                >
                    {{ $tabLabel }}
                </button>
            @endforeach

            @if (in_array($activeTab, ['menu', 'inventory'], true))
                <button
                    type="button"
                    wire:click="$toggle('showArchived')"
                    @class([
                        'rounded-lg px-3 py-2 text-xs font-semibold transition',
                        'bg-amber text-charcoal' => $showArchived,
                        'border border-sage bg-surface text-charcoal/80 hover:border-amber' => ! $showArchived,
                    ])
                >
                    {{ $showArchived ? 'Viewing Archived' : 'View Archived' }}
                </button>
            @endif
        </div>

        @if ($activeTab !== 'gcash')
            <input
                type="search"
                wire:model.live.debounce.200ms="search"
                placeholder="Search {{ match ($activeTab) { 'menu' => 'menu or category...', 'inventory' => 'ingredient or station...', 'tables' => 'table name...', 'staff' => 'staff name, username, role...', default => 'items...' } }}"
                class="w-full rounded-lg border-sage bg-white px-3 py-2 text-xs text-charcoal placeholder:text-charcoal/40 focus:border-pine focus:ring-pine sm:w-64"
            >
        @endif
    </div>

    <!-- TAB 1: MENU & RECIPES -->
    @if ($activeTab === 'menu')
        <div class="mt-6 grid items-start gap-6 lg:grid-cols-12">
            <div class="rounded-lg border border-sage bg-surface p-5 lg:col-span-5">
                <div class="flex items-center justify-between">
                    <h2 class="text-base font-semibold text-forest">
                        {{ $editingMenuItemId ? 'Edit Dish & Recipe' : 'Add New Menu Item & Recipe' }}
                    </h2>
                    @if ($editingMenuItemId)
                        <button type="button" wire:click="resetMenuForm" class="text-xs font-medium text-pine hover:underline">+ New Item</button>
                    @endif
                </div>
                <p class="mt-0.5 text-xs text-charcoal/60">Link raw ingredients (e.g. 0.100 kg Beef Chuck + 1 pcs Fresh Egg) for automatic Sold-Out detection.</p>

                <form wire:submit="saveMenuItem" class="mt-4 space-y-3.5">
                    <div>
                        <x-input-label value="Category" />
                        <select wire:model.live="menuCategoryId" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs text-charcoal focus:border-pine focus:ring-pine">
                            @foreach ($categories as $cat)
                                <option value="{{ $cat->id }}">{{ $cat->name }} ({{ $cat->station->label() }})</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="grid grid-cols-3 gap-2">
                        <div class="col-span-2">
                            <x-input-label value="Dish / Drink Name" />
                            <x-text-input wire:model="menuName" type="text" class="mt-1 block w-full text-xs" placeholder="e.g. Beef Sisig" required />
                            <x-input-error :messages="$errors->get('menuName')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label value="Price (₱)" />
                            <x-text-input wire:model="menuPrice" type="number" step="0.01" min="1" class="mt-1 block w-full text-xs tabular-nums" required />
                        </div>
                    </div>

                    <div>
                        <x-input-label value="Description (optional)" />
                        <x-text-input wire:model="menuDescription" type="text" class="mt-1 block w-full text-xs" />
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <x-input-label value="Drink Temp (Optional)" />
                            <select wire:model="menuDrinkTemp" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs text-charcoal">
                                <option value="">None / Food</option>
                                <option value="hot">Hot Drink</option>
                                <option value="cold">Cold Drink</option>
                            </select>
                        </div>
                        <div class="flex flex-col justify-end gap-1.5 pb-1">
                            <label class="inline-flex items-center gap-2 text-xs text-charcoal">
                                <input type="checkbox" wire:model="menuIsActive" class="rounded border-sage text-forest focus:ring-pine">
                                <span>Active on Menu</span>
                            </label>
                            <label class="inline-flex items-center gap-2 text-xs text-charcoal">
                                <input type="checkbox" wire:model.live="menuIsBucketEligible" class="rounded border-sage text-forest focus:ring-pine">
                                <span>Bucket Eligible (6 pcs)</span>
                            </label>
                        </div>
                    </div>

                    @if ($menuIsBucketEligible)
                        <div>
                            <x-input-label value="Bucket Discount (₱ per 6 drinks)" />
                            <x-text-input wire:model="menuBucketDiscount" type="number" step="0.01" min="0" class="mt-1 block w-full text-sm tabular-nums" placeholder="e.g. 20.00 or 15.00" />
                            <x-input-error :messages="$errors->get('menuBucketDiscount')" class="mt-1" />
                        </div>
                    @endif

                    @if ($isAlcoholicMenuCategory)
                        <div class="rounded-lg border border-sage bg-canvas/70 px-3 py-2 text-[11px] text-charcoal/70">
                            Alcoholic drinks do not require recipe ingredient measurements.
                        </div>
                    @else
                        <div class="border-t border-sage pt-3">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-semibold text-forest">
                                    Recipe Ingredients ({{ $categories->firstWhere('id', (int) $menuCategoryId)?->station->label() ?? 'Station' }} Stocks)
                                </span>
                                <button type="button" wire:click="addRecipeRow" class="text-xs font-medium text-pine hover:underline">+ Add Ingredient</button>
                            </div>

                            <div class="mt-2 space-y-2">
                                @forelse ($recipeRows as $idx => $row)
                                    <div class="flex items-center gap-2 rounded-lg border border-sage bg-white p-2">
                                        <select wire:model="recipeRows.{{ $idx }}.inventory_item_id" class="block w-full rounded border-sage bg-canvas text-xs">
                                            <option value="">-- Select Ingredient --</option>
                                            @foreach ($recipeIngredients as $inv)
                                                <option value="{{ $inv->id }}">{{ $inv->name }} ({{ $inv->unit }})</option>
                                            @endforeach
                                        </select>
                                        <input type="number" step="0.001" min="0.001" wire:model="recipeRows.{{ $idx }}.quantity" class="w-24 rounded border-sage bg-white text-right text-xs tabular-nums" placeholder="Qty">
                                        <button type="button" wire:click="removeRecipeRow({{ $idx }})" class="text-xs text-charcoal/50 hover:text-charcoal">✕</button>
                                    </div>
                                @empty
                                    <p class="rounded-lg border border-dashed border-sage bg-white/60 px-3 py-2 text-[11px] text-charcoal/60">
                                        No ingredients linked yet. Click <strong>+ Add Ingredient</strong> to link stock items.
                                    </p>
                                @endforelse
                            </div>
                        </div>
                    @endif

                    <x-primary-button class="w-full text-xs">
                        {{ $editingMenuItemId ? 'Save Changes' : 'Create Menu Item' }}
                    </x-primary-button>
                </form>
            </div>

            <div class="space-y-3 lg:col-span-7">
                <div class="flex flex-wrap gap-1.5">
                    @foreach ([
                        'all' => ['label' => 'All Items', 'icon' => 'all'],
                        'kitchen' => ['label' => 'Kitchen', 'icon' => 'food'],
                        'bar' => ['label' => 'Bar & Café', 'icon' => 'drink'],
                        'bucket' => ['label' => 'Bucket Eligible', 'icon' => 'bucket'],
                    ] as $mKey => $mMeta)
                        <button
                            type="button"
                            wire:click="$set('menuFilter', '{{ $mKey }}')"
                            @class([
                                'inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-medium transition',
                                'bg-forest text-white shadow-sm' => $menuFilter === $mKey,
                                'border border-sage bg-white text-charcoal/80 hover:border-pine' => $menuFilter !== $mKey,
                            ])
                        >
                            @if ($mMeta['icon'] === 'all')
                                <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" /></svg>
                            @elseif ($mMeta['icon'] === 'drink')
                                <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 5h10v11a3 3 0 01-3 3H9a3 3 0 01-3-3V5zm10 3h2a2 2 0 012 2v3a2 2 0 01-2 2h-2" /></svg>
                            @elseif ($mMeta['icon'] === 'bucket')
                                <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 9h14l-1.5 10a1 1 0 01-1 .85H7.5a1 1 0 01-1-.85L5 9zm2 0a5 5 0 0110 0" /></svg>
                            @else
                                <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 4v7a2 2 0 002 2h0v7m-2-9V4m4 0v7m4-7v16m0-9h2a2 2 0 002-2V4" /></svg>
                            @endif
                            <span>{{ $mMeta['label'] }} ({{ $menuCounts[$mKey] ?? 0 }})</span>
                        </button>
                    @endforeach
                    @foreach ($categories as $cat)
                        @php
                            $cKey = 'cat_'.$cat->id;
                            $cCount = $menuCounts[$cKey] ?? 0;
                            $cLower = strtolower($cat->name);
                            $cIcon = match (true) {
                                str_contains($cLower, 'coffee') => 'coffee',
                                str_contains($cLower, 'one shot') => 'shot',
                                str_contains($cLower, 'whisky') || str_contains($cLower, 'scotch') || str_contains($cLower, 'bourbon') => 'bottle',
                                str_contains($cLower, 'alcohol') || str_contains($cLower, 'bar') => 'drink',
                                str_contains($cLower, 'vegetable') => 'veg',
                                str_contains($cLower, 'soup') => 'soup',
                                str_contains($cLower, 'fish') => 'fish',
                                str_contains($cLower, 'value') || str_contains($cLower, 'pulutan') => 'meal',
                                default => 'food',
                            };
                        @endphp
                        @if ($cCount > 0)
                            <button
                                type="button"
                                wire:click="$set('menuFilter', '{{ $cKey }}')"
                                @class([
                                    'inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-xs font-medium transition',
                                    'bg-forest text-white shadow-sm' => $menuFilter === $cKey,
                                    'border border-sage bg-white text-charcoal/80 hover:border-pine' => $menuFilter !== $cKey,
                                ])
                            >
                                @if ($cIcon === 'coffee')
                                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 10h12v5a5 5 0 01-5 5H9a5 5 0 01-5-5v-5zm12 1h2a2 2 0 010 4h-2" /></svg>
                                @elseif ($cIcon === 'shot')
                                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M7 5h10l-1.5 14h-7L7 5zm1.5 5h7" /></svg>
                                @elseif ($cIcon === 'bottle')
                                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10 3h4v3l2 3v11a1 1 0 01-1 1H9a1 1 0 01-1-1V9l2-3V3z" /></svg>
                                @elseif ($cIcon === 'drink')
                                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 5h10v11a3 3 0 01-3 3H9a3 3 0 01-3-3V5zm10 3h2a2 2 0 012 2v3a2 2 0 01-2 2h-2" /></svg>
                                @elseif ($cIcon === 'veg')
                                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 19c7 0 13-6 14-14-8 1-14 7-14 14zm0 0l7-7" /></svg>
                                @elseif ($cIcon === 'soup')
                                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 12h16a8 8 0 01-16 0z" /></svg>
                                @elseif ($cIcon === 'fish')
                                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 12c3.5-4 8.5-5 13-2l5-3v10l-5-3c-4.5 3-9.5 2-13-2z" /></svg>
                                @elseif ($cIcon === 'meal')
                                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 7h16v10a2 2 0 01-2 2H6a2 2 0 01-2-2V7zm8 0v12M4 13h8" /></svg>
                                @else
                                    <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 4v7a2 2 0 002 2h0v7m-2-9V4m4 0v7m4-7v16m0-9h2a2 2 0 002-2V4" /></svg>
                                @endif
                                <span>{{ $cat->name }} ({{ $cCount }})</span>
                            </button>
                        @endif
                    @endforeach
                </div>

                <div class="overflow-hidden rounded-lg border border-sage bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-sage text-xs">
                        <thead class="bg-surface/80">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold">Item & Recipe</th>
                                <th class="px-3 py-3 text-left font-semibold">Category</th>
                                <th class="px-3 py-3 text-right font-semibold">Price</th>
                                <th class="px-4 py-3 text-right font-semibold">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-sage">
                            @forelse ($menuItems as $mi)
                                <tr class="hover:bg-canvas/60">
                                    <td class="px-4 py-2.5">
                                        <div class="font-semibold text-charcoal">{{ $mi->name }}</div>
                                        <div class="mt-0.5 text-[11px] text-charcoal/60">
                                            @forelse ($mi->menuIngredients as $ing)
                                                <span class="mr-2">{{ rtrim(rtrim(number_format((float) $ing->quantity, 3, '.', ''), '0'), '.') }} {{ $ing->inventoryItem?->unit }} {{ $ing->inventoryItem?->name }}</span>
                                            @empty
                                                <span>No recipe linked</span>
                                            @endforelse
                                        </div>
                                    </td>
                                    <td class="px-3 py-2.5 text-charcoal/75">{{ $mi->category?->name }}</td>
                                    <td class="px-3 py-2.5 text-right font-semibold tabular-nums">₱{{ number_format((float) $mi->price, 2) }}</td>
                                    <td class="px-4 py-2.5 text-right">
                                        <div class="inline-flex items-center gap-1.5">
                                            <button type="button" wire:click="editMenuItem({{ $mi->id }})" class="rounded border border-pine bg-surface px-2.5 py-1 text-xs font-medium text-forest transition hover:bg-forest hover:text-white">
                                                Edit
                                            </button>
                                            <button
                                                type="button"
                                                @click="askConfirm(
                                                    @js($mi->is_archived ? 'Restore Menu Item?' : 'Archive Menu Item?'),
                                                    @js($mi->is_archived ? 'Restore ' . $mi->name . ' back to active POS & menus?' : 'Archive ' . $mi->name . '? It will be hidden from POS and active menus until restored.'),
                                                    @js($mi->is_archived ? 'Confirm Restore' : 'Confirm Archive'),
                                                    'toggleArchiveMenuItem',
                                                    {{ $mi->id }},
                                                    {{ $mi->is_archived ? 'true' : 'false' }}
                                                )"
                                                @class([
                                                    'rounded border px-2.5 py-1 text-xs font-medium transition',
                                                    'border-selected bg-selected/15 text-selected hover:bg-selected hover:text-white' => $mi->is_archived,
                                                    'border-amber bg-amber/25 text-charcoal hover:bg-amber' => ! $mi->is_archived,
                                                ])
                                            >
                                                {{ $mi->is_archived ? 'Restore' : 'Archive' }}
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="px-4 py-8 text-center text-charcoal/55">
                                        {{ $showArchived ? 'No archived menu items.' : 'No active menu items.' }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                </div>
            </div>
        </div>
    @endif

    <!-- TAB 2: INVENTORY -->
    @if ($activeTab === 'inventory')
        <div class="mt-6 grid items-start gap-6 lg:grid-cols-12">
            <div class="rounded-lg border border-sage bg-surface p-5 lg:col-span-4">
                <h2 class="text-base font-semibold text-forest">Add Inventory Item</h2>
                <form wire:submit="createInventoryItem" class="mt-4 space-y-3">
                    <div>
                        <x-input-label value="Item Name" />
                        <x-text-input wire:model="invName" type="text" class="mt-1 block w-full text-xs" required />
                        <x-input-error :messages="$errors->get('invName')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label value="Inventory Category / Type" />
                        <select wire:model.live="invItemType" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs">
                            <option value="ingredient">Raw Ingredient / Drink Stock</option>
                            <option value="equipment">Billiard Equipment (Cue, Ball, Sleeve, Shaper)</option>
                            <option value="supply">Operational Supply (Tissue, etc.)</option>
                        </select>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <x-input-label value="Station" />
                            <select wire:model.live="invStation" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs">
                                <option value="kitchen">Kitchen</option>
                                <option value="bar">Bar</option>
                            </select>
                        </div>
                        <div>
                            <x-input-label value="Unit" />
                            <select wire:model="invUnit" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs">
                                <option value="kg">kg</option>
                                <option value="pcs">pcs</option>
                                <option value="g">g</option>
                                <option value="ml">ml</option>
                                <option value="L">L</option>
                                <option value="can">can</option>
                                <option value="bottle">bottle</option>
                                <option value="pack">pack</option>
                            </select>
                        </div>
                    </div>
                    @if ($invItemType === 'ingredient')
                        <div>
                            <x-input-label value="Ingredient Categories (Select one or more)" />
                            <div class="mt-1.5 flex flex-wrap gap-2 rounded-lg border border-sage bg-white p-2.5">
                                @foreach ($categories->filter(fn ($c) => $c->station->value === $invStation) as $catOpt)
                                    <label class="inline-flex cursor-pointer items-center gap-1.5 text-xs text-charcoal">
                                        <input type="checkbox" wire:model="invCategoryTags" value="{{ $catOpt->name }}" class="rounded border-sage text-forest focus:ring-pine">
                                        <span>{{ $catOpt->name }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @endif
                    <div class="grid grid-cols-3 gap-2">
                        <div>
                            <x-input-label value="Initial Qty" />
                            <x-text-input wire:model="invStockQty" type="number" step="0.001" min="0" class="mt-1 block w-full text-xs tabular-nums" required />
                        </div>
                        <div>
                            <x-input-label value="Min Alert" />
                            <x-text-input wire:model="invMinQty" type="number" step="0.001" min="0" class="mt-1 block w-full text-xs tabular-nums" required />
                        </div>
                        <div>
                            <x-input-label value="Cost (₱)" />
                            <x-text-input wire:model="invUnitCost" type="number" step="0.01" min="0" class="mt-1 block w-full text-xs tabular-nums" />
                        </div>
                    </div>
                    <div>
                        <x-input-label value="Expiry Date (Optional)" />
                        <x-text-input wire:model="invExpiresAt" type="date" class="mt-1 block w-full text-xs tabular-nums" />
                    </div>
                    <x-primary-button class="w-full text-xs">Add Inventory Item</x-primary-button>
                </form>
            </div>

            <div class="space-y-3 lg:col-span-8">
                <div class="flex flex-wrap gap-1.5">
                    @foreach ([
                        'all' => ['label' => 'All Items', 'icon' => 'all'],
                        'kitchen_raw' => ['label' => 'Kitchen · Raw Ingredients', 'icon' => 'food'],
                        'bar_raw' => ['label' => 'Bar & Café · Raw Ingredients', 'icon' => 'drink'],
                        'billiards_equipment' => ['label' => 'Billiard Equipment', 'icon' => 'billiards'],
                        'supplies' => ['label' => 'Operational Supplies', 'icon' => 'supply'],
                    ] as $fKey => $fMeta)
                        <button
                            type="button"
                            wire:click="$set('invFilter', '{{ $fKey }}')"
                            @class([
                                'inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-medium transition',
                                'bg-forest text-white shadow-sm' => $invFilter === $fKey,
                                'border border-sage bg-white text-charcoal/80 hover:border-pine' => $invFilter !== $fKey,
                            ])
                        >
                            @if ($fMeta['icon'] === 'all')
                                <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16" /></svg>
                            @elseif ($fMeta['icon'] === 'food')
                                <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 4v7a2 2 0 002 2h0v7m-2-9V4m4 0v7m4-7v16m0-9h2a2 2 0 002-2V4" /></svg>
                            @elseif ($fMeta['icon'] === 'drink')
                                <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 5h10v11a3 3 0 01-3 3H9a3 3 0 01-3-3V5zm10 3h2a2 2 0 012 2v3a2 2 0 01-2 2h-2" /></svg>
                            @elseif ($fMeta['icon'] === 'billiards')
                                <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" /><circle cx="12" cy="12" r="3" /></svg>
                            @else
                                <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" /></svg>
                            @endif
                            <span>{{ $fMeta['label'] }} ({{ $invCounts[$fKey] ?? 0 }})</span>
                        </button>
                    @endforeach
                </div>

                <div class="overflow-hidden rounded-lg border border-sage bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-sage text-xs">
                        <thead class="bg-surface/80">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold">Item &amp; Status</th>
                                <th class="px-3 py-3 text-left font-semibold">Category / Station</th>
                                <th class="px-3 py-3 text-right font-semibold">On Hand</th>
                                <th class="px-3 py-3 text-left font-semibold">Expiry Date</th>
                                <th class="px-4 py-3 text-right font-semibold">Adjust &amp; Archive</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-sage">
                            @forelse ($inventoryItems as $inv)
                                @php $meta = $inv->statusMeta(); @endphp
                                <tr>
                                    <td class="px-4 py-2.5">
                                        <div class="font-semibold text-charcoal">{{ $inv->name }}</div>
                                        <span class="mt-1 inline-block rounded border px-1.5 py-0.5 text-[10px] font-semibold {{ $meta['badgeClass'] }}">
                                            {{ $meta['label'] }}
                                        </span>
                                    </td>
                                    @php
                                        $typeLabel = match ($inv->item_type ?? 'ingredient') {
                                            'equipment' => 'Billiard Equipment',
                                            'supply' => 'Operational Supply',
                                            default => $inv->station->label().' · Raw Ingredient',
                                        };
                                    @endphp
                                    <td class="px-3 py-2.5">
                                        <span class="inline-block rounded border border-sage bg-surface px-2 py-0.5 text-[11px] font-medium text-charcoal">
                                            {{ $typeLabel }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-2.5 text-right font-semibold tabular-nums">{{ $inv->formattedQty() }} {{ $inv->unit }}</td>
                                    <td class="px-3 py-2.5">
                                        @if (! $inv->is_archived)
                                            <div class="flex items-center gap-1">
                                                <input
                                                    type="date"
                                                    wire:model="expiryDates.{{ $inv->id }}"
                                                    value="{{ $inv->expires_at?->toDateString() }}"
                                                    class="rounded border-sage bg-canvas px-1.5 py-1 text-[11px] tabular-nums"
                                                >
                                                <button type="button" wire:click="saveInventoryExpiry({{ $inv->id }})" class="rounded border border-pine bg-surface px-2 py-1 text-[10px] font-medium text-forest hover:bg-forest hover:text-white">Set</button>
                                            </div>
                                        @else
                                            <span class="text-charcoal/55 tabular-nums">{{ $inv->expires_at?->format('M j, Y') ?? '—' }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2.5 text-right">
                                        <div class="inline-flex items-center gap-1.5">
                                            @if (! $inv->is_archived)
                                                <input type="number" step="0.001" wire:model="adjustQty.{{ $inv->id }}" placeholder="+10 / -2" class="w-24 rounded border-sage bg-canvas px-2 py-1 text-right text-xs tabular-nums">
                                                <button type="button" wire:click="applyStockAdjustment({{ $inv->id }})" class="rounded bg-forest px-2.5 py-1 text-xs font-medium text-white transition hover:bg-pine">Apply</button>
                                            @endif
                                            <button
                                                type="button"
                                                @click="askConfirm(
                                                    @js($inv->is_archived ? 'Restore Inventory Item?' : 'Archive Inventory Item?'),
                                                    @js($inv->is_archived ? 'Restore ' . $inv->name . ' back to active stock?' : 'Archive ' . $inv->name . '? It will be hidden from active Kitchen/Cashier stock and Shopping Lists until restored.'),
                                                    @js($inv->is_archived ? 'Confirm Restore' : 'Confirm Archive'),
                                                    'toggleArchiveInventoryItem',
                                                    {{ $inv->id }},
                                                    {{ $inv->is_archived ? 'true' : 'false' }}
                                                )"
                                                @class([
                                                    'rounded border px-2.5 py-1 text-xs font-medium transition',
                                                    'border-selected bg-selected/15 text-selected hover:bg-selected hover:text-white' => $inv->is_archived,
                                                    'border-amber bg-amber/25 text-charcoal hover:bg-amber' => ! $inv->is_archived,
                                                ])
                                            >
                                                {{ $inv->is_archived ? 'Restore' : 'Archive' }}
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-4 py-8 text-center text-charcoal/55">
                                        {{ $showArchived ? 'No archived inventory items.' : 'No active inventory items.' }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                </div>
            </div>
        </div>
    @endif

    <!-- TAB 3: BILLIARD TABLES & PHOTOS -->
    @if ($activeTab === 'tables')
        <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($tables as $t)
                <div class="rounded-lg border border-sage bg-white p-5 shadow-sm">
                    <div class="flex items-center justify-between">
                        <div>
                            <div class="text-base font-semibold text-forest">{{ $t->name }}</div>
                            <div class="text-xs text-charcoal/60">{{ $t->type->label() }}</div>
                        </div>
                        <label class="inline-flex items-center gap-1.5 text-xs">
                            <input type="checkbox" wire:model="tableActive.{{ $t->id }}" class="rounded border-sage text-forest focus:ring-pine">
                            <span>Active</span>
                        </label>
                    </div>

                    @if ($t->photo_path)
                        <img src="{{ Storage::disk('public')->url($t->photo_path) }}" alt="{{ $t->name }}" class="mt-3 h-36 w-full rounded-lg border border-sage object-cover">
                    @endif

                    <div class="mt-3 space-y-3">
                        <div>
                            <x-input-label value="Base Hourly Rate (3 PM – 7 PM, ₱)" />
                            <x-text-input wire:model="tableRates.{{ $t->id }}" type="number" step="0.01" min="1" class="mt-1 block w-full text-xs tabular-nums" />
                        </div>
                        <div>
                            <x-input-label value="Peak Rate (7 PM – 1 AM, ₱ · optional)" />
                            <x-text-input wire:model="tablePeakRates.{{ $t->id }}" type="number" step="0.01" min="1" placeholder="Same as base rate" class="mt-1 block w-full text-xs tabular-nums" />
                        </div>
                        <div>
                            <x-input-label value="Upload Table Photo (optional)" />
                            <input type="file" wire:model="tablePhotoUploads.{{ $t->id }}" accept="image/*" class="mt-1 block w-full text-xs">
                            <x-input-error :messages="$errors->get('tablePhotoUploads.'.$t->id)" class="mt-1" />
                        </div>
                        <button type="button" wire:click="saveTable({{ $t->id }})" class="w-full rounded-lg bg-forest px-3 py-2 text-xs font-semibold text-white transition hover:bg-pine">
                            Save Changes
                        </button>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <!-- TAB 4: PAYMENT & QR SETTINGS -->
    @if ($activeTab === 'gcash')
        <div class="mt-6 space-y-6">
            <div class="rounded-lg border border-sage bg-surface p-5">
                <h2 class="text-base font-semibold text-forest">Payment Channels &amp; Scannable QR Codes</h2>
                <p class="mt-0.5 text-xs text-charcoal/65">
                    Configure GCash, MariBank, Maya, or QRPh accounts and upload their QR code images. Active channels appear on Step 3 (Payment) of the Online Reservation flow.
                </p>
            </div>

            <div class="grid gap-6 lg:grid-cols-2">
                @foreach ($paymentChannels as $idx => $channel)
                    <div wire:key="pay-ch-{{ $channel['id'] ?? $idx }}" class="rounded-lg border border-sage bg-surface p-5">
                        <div class="flex items-center justify-between gap-2 border-b border-sage pb-3">
                            <div class="flex items-center gap-2">
                                <span class="text-sm font-semibold text-forest">{{ $channel['label'] }}</span>
                                <span @class([
                                    'rounded-full px-2 py-0.5 text-[11px] font-semibold',
                                    'bg-lime/25 text-forest' => $channel['is_active'] ?? true,
                                    'bg-sage/50 text-charcoal/60' => ! ($channel['is_active'] ?? true),
                                ])>
                                    {{ ($channel['is_active'] ?? true) ? 'Active' : 'Hidden' }}
                                </span>
                            </div>
                            <div class="flex items-center gap-3">
                                <label class="flex cursor-pointer items-center gap-1.5 text-xs font-medium text-charcoal">
                                    <input type="checkbox" wire:model="paymentChannels.{{ $idx }}.is_active" class="rounded border-sage text-forest focus:ring-pine">
                                    Show to customers
                                </label>
                                @if (count($paymentChannels) > 1)
                                    <button
                                        type="button"
                                        wire:click="removePaymentChannel({{ $idx }})"
                                        class="text-xs font-medium text-red-700 hover:underline"
                                    >
                                        Remove
                                    </button>
                                @endif
                            </div>
                        </div>

                        <div class="mt-4 grid gap-4 sm:grid-cols-12">
                            <div class="space-y-3 sm:col-span-7">
                                <div>
                                    <x-input-label value="Payment Method Name" />
                                    <x-text-input wire:model="paymentChannels.{{ $idx }}.label" type="text" class="mt-1 block w-full text-xs" placeholder="e.g. GCash, MariBank, Maya" required />
                                </div>
                                <div>
                                    <x-input-label value="Account Name" />
                                    <x-text-input wire:model="paymentChannels.{{ $idx }}.account_name" type="text" class="mt-1 block w-full text-xs" required />
                                </div>
                                <div>
                                    <x-input-label value="Account / Mobile Number (Optional)" />
                                    <x-text-input wire:model="paymentChannels.{{ $idx }}.account_number" type="text" class="mt-1 block w-full text-xs tabular-nums" placeholder="e.g. 0917 555 0097" />
                                </div>
                                <div>
                                    <x-input-label value="Instructions" />
                                    <textarea wire:model="paymentChannels.{{ $idx }}.instructions" rows="2" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs focus:border-pine focus:ring-pine"></textarea>
                                </div>
                            </div>

                            <div class="flex flex-col items-center justify-between rounded-lg border border-sage bg-white p-3 sm:col-span-5">
                                <div class="w-full text-center">
                                    <div class="text-[11px] font-semibold uppercase tracking-wider text-charcoal/60">QR Code</div>
                                    @if (! empty($channel['qr_url']))
                                        <img
                                            src="{{ $channel['qr_url'] }}"
                                            alt="{{ $channel['label'] }} QR Code"
                                            class="mx-auto mt-2 h-36 w-36 rounded border border-sage object-contain bg-white p-1"
                                        >
                                    @else
                                        <div class="mx-auto mt-2 flex h-36 w-36 flex-col items-center justify-center rounded border border-dashed border-sage bg-canvas/60 p-3 text-center text-[11px] text-charcoal/50">
                                            No QR uploaded yet
                                        </div>
                                    @endif
                                </div>

                                <div class="mt-3 w-full space-y-2">
                                    <input
                                        type="file"
                                        wire:model="paymentQrUploads.{{ $idx }}"
                                        accept="image/*"
                                        class="block w-full text-[11px] text-charcoal file:mr-2 file:rounded file:border-0 file:bg-forest/10 file:px-2 file:py-1 file:text-[11px] file:font-semibold file:text-forest hover:file:bg-forest/20"
                                    >
                                    <div wire:loading wire:target="paymentQrUploads.{{ $idx }}" class="text-[11px] font-medium text-pine">
                                        Uploading QR…
                                    </div>
                                    <x-input-error :messages="$errors->get('paymentQrUploads.' . $idx)" class="text-[11px]" />
                                    @if (! empty($channel['qr_url']))
                                        <button
                                            type="button"
                                            wire:click="removePaymentChannelQr({{ $idx }})"
                                            class="w-full text-center text-[11px] font-medium text-red-700 hover:underline"
                                        >
                                            Remove QR Image
                                        </button>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <div class="mt-4 flex justify-end border-t border-sage pt-3">
                            <x-primary-button type="button" wire:click="savePaymentChannel({{ $idx }})">
                                Save {{ $channel['label'] }}
                            </x-primary-button>
                        </div>
                    </div>
                @endforeach
            </div>

            <!-- Add New Payment Channel -->
            <div class="rounded-lg border border-sage bg-surface p-5">
                <h3 class="text-sm font-semibold text-forest">+ Add Another Payment Method (e.g. Maya, BPI, QRPh)</h3>
                <form wire:submit="addPaymentChannel" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <x-input-label value="Method Name" />
                        <x-text-input wire:model="newChannelLabel" type="text" class="mt-1 block w-full text-xs" placeholder="e.g. Maya / QRPh" required />
                        <x-input-error :messages="$errors->get('newChannelLabel')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label value="Account Name" />
                        <x-text-input wire:model="newChannelAccountName" type="text" class="mt-1 block w-full text-xs" placeholder="Hub 97 Billiards & Restobar" required />
                        <x-input-error :messages="$errors->get('newChannelAccountName')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label value="Account / Mobile Number" />
                        <x-text-input wire:model="newChannelAccountNumber" type="text" class="mt-1 block w-full text-xs tabular-nums" placeholder="Optional for QR-only" />
                    </div>
                    <div>
                        <x-input-label value="QR Code Image (Optional)" />
                        <input
                            type="file"
                            wire:model="newChannelQrUpload"
                            accept="image/*"
                            class="mt-1 block w-full rounded-lg border border-sage bg-white p-1.5 text-xs text-charcoal"
                        >
                        <x-input-error :messages="$errors->get('newChannelQrUpload')" class="mt-1" />
                    </div>
                    <div class="sm:col-span-2 lg:col-span-3">
                        <x-input-label value="Instructions" />
                        <x-text-input wire:model="newChannelInstructions" type="text" class="mt-1 block w-full text-xs" placeholder="Scan the QR code to pay the exact amount, then upload your receipt screenshot." />
                    </div>
                    <div class="flex items-end">
                        <x-primary-button class="w-full justify-center">Add Payment Method</x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- TAB 5: STAFF ACCOUNTS -->
    @if ($activeTab === 'staff')
        <div class="mt-6 grid items-start gap-6 lg:grid-cols-12">
            <div class="rounded-lg border border-sage bg-surface p-5 lg:col-span-4">
                <h2 class="text-base font-semibold text-forest">Create Staff Account</h2>
                <form wire:submit="createStaffUser" class="mt-4 space-y-3">
                    <div>
                        <x-input-label value="Full Name" />
                        <x-text-input wire:model="staffName" type="text" class="mt-1 block w-full text-xs" required />
                    </div>
                    <div>
                        <x-input-label value="Username" />
                        <x-text-input wire:model="staffUsername" type="text" class="mt-1 block w-full text-xs" required />
                        <x-input-error :messages="$errors->get('staffUsername')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label value="Email" />
                        <x-text-input wire:model="staffEmail" type="email" class="mt-1 block w-full text-xs" required />
                        <x-input-error :messages="$errors->get('staffEmail')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label value="Role" />
                        <select wire:model="staffRole" class="mt-1 block w-full rounded-lg border-sage bg-white text-xs">
                            <option value="cashier">Cashier / Barista</option>
                            <option value="kitchen_chief">Kitchen Chief</option>
                            <option value="owner">Owner</option>
                        </select>
                    </div>
                    <div>
                        <x-input-label value="Password" />
                        <x-text-input wire:model="staffPassword" type="password" class="mt-1 block w-full text-xs" required />
                    </div>
                    <x-primary-button class="w-full text-xs">Create Account</x-primary-button>
                </form>
            </div>

            <div class="overflow-hidden rounded-lg border border-sage bg-white shadow-sm lg:col-span-8">
                <table class="min-w-full divide-y divide-sage text-xs">
                    <thead class="bg-surface/80">
                        <tr>
                            <th class="px-4 py-3 text-left font-semibold">Staff</th>
                            <th class="px-3 py-3 text-left font-semibold">Username</th>
                            <th class="px-3 py-3 text-left font-semibold">Role</th>
                            <th class="px-3 py-3 text-left font-semibold">Status</th>
                            <th class="px-4 py-3 text-right font-semibold">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sage">
                        @foreach ($staffUsers as $u)
                            <tr>
                                <td class="px-4 py-2.5">
                                    <div class="font-semibold text-charcoal">{{ $u->name }}</div>
                                    <div class="text-[11px] text-charcoal/55">{{ $u->email }}</div>
                                </td>
                                <td class="px-3 py-2.5 font-medium">{{ $u->username }}</td>
                                <td class="px-3 py-2.5">{{ $u->role->label() }}</td>
                                <td class="px-3 py-2.5">
                                    <span @class([
                                        'rounded-full px-2 py-0.5 text-[11px] font-semibold',
                                        'bg-selected/15 text-selected' => $u->is_active,
                                        'bg-amber/30 text-charcoal' => ! $u->is_active,
                                    ])>{{ $u->is_active ? 'Active' : 'Archived' }}</span>
                                </td>
                                <td class="px-4 py-2.5 text-right">
                                    @if ($u->id !== auth()->id())
                                        <button
                                            type="button"
                                            @click="askConfirm(
                                                @js($u->is_active ? 'Archive Staff Account?' : 'Restore Staff Account?'),
                                                @js($u->is_active ? 'Archive ' . $u->name . ' (' . $u->username . ')? They will no longer be able to log in until restored.' : 'Restore ' . $u->name . ' (' . $u->username . ')? They will be able to log in again.'),
                                                @js($u->is_active ? 'Confirm Archive' : 'Confirm Restore'),
                                                'toggleStaffActive',
                                                {{ $u->id }},
                                                {{ $u->is_active ? 'false' : 'true' }}
                                            )"
                                            @class([
                                                'rounded border px-2.5 py-1 text-xs font-medium transition',
                                                'border-amber bg-amber/25 text-charcoal hover:bg-amber' => $u->is_active,
                                                'border-selected bg-selected/15 text-selected hover:bg-selected hover:text-white' => ! $u->is_active,
                                            ])
                                        >
                                            {{ $u->is_active ? 'Archive' : 'Restore' }}
                                        </button>
                                    @else
                                        <span class="text-[11px] text-charcoal/45">Current</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <!-- Hub 97 Palette Confirmation Modal (Archive / Restore) -->
    <div
        x-cloak
        x-show="confirmModal.open"
        @keydown.escape.window="confirmModal.open = false"
        class="fixed inset-0 z-50 flex items-center justify-center bg-charcoal/45 p-4 backdrop-blur-xs"
    >
        <div
            @click.away="confirmModal.open = false"
            :class="confirmModal.isRestore ? 'border-selected' : 'border-amber'"
            class="w-full max-w-md rounded-lg border-2 bg-canvas p-5 shadow-md"
        >
            <div class="flex items-start gap-3">
                <span
                    :class="confirmModal.isRestore ? 'bg-selected' : 'bg-amber'"
                    class="mt-1 inline-block h-3 w-3 shrink-0 rounded-full"
                ></span>
                <div class="min-w-0 flex-1">
                    <h3 class="text-base font-semibold text-forest" x-text="confirmModal.title"></h3>
                    <p class="mt-1.5 text-xs leading-relaxed text-charcoal/80" x-text="confirmModal.message"></p>
                </div>
            </div>

            <div class="mt-5 flex items-center justify-end gap-2">
                <button
                    type="button"
                    @click="confirmModal.open = false"
                    class="rounded-lg border border-sage bg-white px-3.5 py-2 text-xs font-medium text-charcoal transition hover:border-pine"
                >
                    Cancel
                </button>
                <button
                    type="button"
                    @click="runConfirm()"
                    :class="confirmModal.isRestore ? 'bg-selected text-white hover:bg-forest' : 'bg-amber text-charcoal hover:bg-amber/85'"
                    class="rounded-lg px-4 py-2 text-xs font-semibold shadow-sm transition"
                    x-text="confirmModal.confirmLabel"
                ></button>
            </div>
        </div>
    </div>
</div>
