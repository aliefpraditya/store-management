<?php

namespace App\Services;

use App\Enums\LabelPrinterLanguage;
use App\Models\Store;
use App\Models\StoreSetting;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * The settings an admin keeps for one store: how its paper (receipt, delivery note, reports) reads, which printers print
 * the receipt and the delivery note, two rules of the stock opname, and the step selling prices worked out from a margin
 * or a percent are rounded up to. Each has a default that holds until it is changed, and a blank text goes back to the default. Must run while the store's tenancy is initialized.
 *
 * @phpstan-type Letterhead array{name: string, address: string|null, phone: string|null}
 * @phpstan-type PrintTarget array{name: string, width_mm: float, height_mm: float|null}
 * @phpstan-type StoreSettings array{receipt_name: string, receipt_address: string, receipt_phone: string, receipt_footer: string, paper_width: int, receipt_printer: string, delivery_note_printer: string, label_printer: string, label_printer_language: string, is_qz_tray_enabled: bool, large_variance_threshold: string, lock_sales_during_opname: bool, auto_print_receipt: bool, selling_price_step: int, vat_rate: float, fixed_drawer_left_cash: string, is_auto_close_day_enabled: bool, auto_close_day_time: string}
 */
class StoreSettingService
{
    public const DEFAULT_RECEIPT_FOOTER = "Barang yang sudah dibeli tidak dapat ditukar atau dikembalikan kecuali ada perjanjian sebelumnya.\nTerimakasih Telah Berbelanja";

    /** The widths of the roll a receipt can be printed on, in millimetres (58 and 80 thermal, 76 for a dot matrix receipt printer such as the Epson TM-U220B). */
    public const PAPER_WIDTHS = [58, 76, 80];

    public const DEFAULT_PAPER_WIDTH = 80;

    /** The continuous form a delivery note is printed on (9.5 x 5.5 inch), in millimetres. */
    private const DELIVERY_NOTE_PAGE_MM = ['width' => 241.3, 'height' => 139.7];

    /** Rupiah. 0 is no rounding: a store rounds selling prices only once it sets a step of its own. */
    public const DEFAULT_SELLING_PRICE_STEP = 0;

    public const MAX_SELLING_PRICE_STEP = 1000000;

    /** Percent. The PPN a store adds to the modal of an item flagged `is_cost_plus_vat` until it sets its own rate. */
    public const DEFAULT_VAT_RATE = '11';

    public const MAX_VAT_RATE = 100;

    /** The hour (24-hour, HH:MM) after which a day without any shift is closed by the system. */
    public const DEFAULT_AUTO_CLOSE_DAY_TIME = '22:00';

    private const KEYS = ['receipt_name', 'receipt_address', 'receipt_phone', 'receipt_footer', 'paper_width', 'receipt_printer', 'delivery_note_printer', 'label_printer', 'label_printer_language', 'is_qz_tray_enabled', 'large_variance_threshold', 'lock_sales_during_opname', 'auto_print_receipt', 'selling_price_step', 'vat_rate', 'fixed_drawer_left_cash', 'is_auto_close_day_enabled', 'auto_close_day_time'];

    /** @var array<string, string|null>|null what the database held when it was first asked, until the next update */
    private ?array $storedSettings = null;

    /**
     * The store's name, address and phone as printed on paper: what was set for the paper, else what the store has.
     *
     * @return Letterhead
     */
    public function letterhead(): array
    {
        /** @var Store $store */
        $store = tenant();
        $stored = $this->stored();

        return [
            'name' => filled($stored['receipt_name'] ?? null) ? $stored['receipt_name'] : $store->name,
            'address' => filled($stored['receipt_address'] ?? null) ? $stored['receipt_address'] : $store->address,
            'phone' => filled($stored['receipt_phone'] ?? null) ? $stored['receipt_phone'] : $store->phone,
        ];
    }

    /**
     * The text that closes a receipt, one line per line break.
     */
    public function receiptFooter(): string
    {
        $footer = $this->stored()['receipt_footer'] ?? null;

        return filled($footer) ? $footer : self::DEFAULT_RECEIPT_FOOTER;
    }

    /**
     * @return int one of {@see self::PAPER_WIDTHS}
     */
    public function paperWidth(): int
    {
        $width = (int) ($this->stored()['paper_width'] ?? self::DEFAULT_PAPER_WIDTH);

        return in_array($width, self::PAPER_WIDTHS, true) ? $width : self::DEFAULT_PAPER_WIDTH;
    }

    /**
     * Where the receipt (and the other roll prints: return, order, shift report) is printed: the printer named for it and
     * the roll it is loaded with. Null while no printer is named.
     *
     * @return PrintTarget|null
     */
    public function receiptPrintTarget(): ?array
    {
        $name = $this->printerNamed('receipt_printer');

        return $name === null ? null : ['name' => $name, 'width_mm' => (float) $this->paperWidth(), 'height_mm' => null];
    }

    /**
     * Where the delivery note is printed: the printer named for it, loaded with continuous form. Null while no printer is named.
     *
     * @return PrintTarget|null
     */
    public function deliveryNotePrintTarget(): ?array
    {
        $name = $this->printerNamed('delivery_note_printer');

        return $name === null ? null : ['name' => $name, 'width_mm' => self::DELIVERY_NOTE_PAGE_MM['width'], 'height_mm' => self::DELIVERY_NOTE_PAGE_MM['height']];
    }

    /**
     * Where the barcode stickers are printed: the label printer named for them and the command language it is set to. The
     * stock they are printed on is chosen in the print window, so it is not part of the target. Null while no printer is named.
     *
     * @return array{name: string, language: string}|null
     */
    public function labelPrintTarget(): ?array
    {
        $name = $this->printerNamed('label_printer');

        return $name === null ? null : ['name' => $name, 'language' => $this->labelPrinterLanguage()->value];
    }

    public function labelPrinterLanguage(): LabelPrinterLanguage
    {
        return LabelPrinterLanguage::tryFrom((string) ($this->stored()['label_printer_language'] ?? '')) ?? LabelPrinterLanguage::DEFAULT;
    }

    /**
     * Whether prints go straight to the named printers through QZ Tray, a small program on the cashier's computer, instead
     * of opening the browser's print dialog.
     */
    public function isQzTrayEnabled(): bool
    {
        return ($this->stored()['is_qz_tray_enabled'] ?? '0') === '1';
    }

    /**
     * What an opname variance is worth (in rupiah, at the last cost price) before it needs a reason; null when
     * there is no such limit.
     */
    public function largeVarianceThreshold(): ?BigDecimal
    {
        $threshold = $this->stored()['large_variance_threshold'] ?? null;

        return filled($threshold) && BigDecimal::of($threshold)->isPositive() ? BigDecimal::of($threshold) : null;
    }

    public function isSalesLockedDuringOpname(): bool
    {
        return ($this->stored()['lock_sales_during_opname'] ?? '0') === '1';
    }

    /**
     * Whether the till prints the receipt by itself once a sale is paid, so the cashier does not press print each time.
     */
    public function isReceiptPrintedAutomatically(): bool
    {
        return ($this->stored()['auto_print_receipt'] ?? '0') === '1';
    }

    /**
     * The multiple, in rupiah, that a selling price worked out from a rule is rounded up to: a margin typed on the item
     * form, and a percent or margin rule of a bulk price change. It also rounds up the subtotal of a receipt or order
     * line sold in a decimal quantity and the total of a receipt or order, whose difference is kept silently as the sale's
     * `rounding_amount` (see {@see CartPricer}). 0 means no rounding, which is also what a blank setting gives.
     */
    public function sellingPriceStep(): int
    {
        $step = $this->stored()['selling_price_step'] ?? null;

        return filled($step) ? (int) $step : self::DEFAULT_SELLING_PRICE_STEP;
    }

    /**
     * The PPN, in percent, that is added to the modal of an item flagged `is_cost_plus_vat` before its markup is worked out
     * (item form and bulk price change). A blank setting gives {@see self::DEFAULT_VAT_RATE}.
     */
    public function vatRate(): BigDecimal
    {
        $rate = $this->stored()['vat_rate'] ?? null;

        return BigDecimal::of(filled($rate) ? $rate : self::DEFAULT_VAT_RATE);
    }

    /**
     * What the store always leaves in the drawer for the next shift, in rupiah; null while the store sets none. The close
     * shift window starts from it, and the cashier may still change it.
     */
    public function fixedDrawerLeftCash(): ?int
    {
        $amount = $this->stored()['fixed_drawer_left_cash'] ?? null;

        return filled($amount) ? (int) $amount : null;
    }

    /**
     * Whether a day on which no shift was opened is closed by the system once {@see self::autoCloseDayTime()} has passed.
     * On until the store turns it off.
     */
    public function isDayClosedAutomatically(): bool
    {
        return ($this->stored()['is_auto_close_day_enabled'] ?? '1') === '1';
    }

    /**
     * @return string HH:MM, 24-hour
     */
    public function autoCloseDayTime(): string
    {
        $time = $this->stored()['auto_close_day_time'] ?? null;

        return is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1 ? $time : self::DEFAULT_AUTO_CLOSE_DAY_TIME;
    }

    /**
     * Every setting as the settings page shows it.
     *
     * @return StoreSettings
     */
    public function all(): array
    {
        $stored = $this->stored();

        return [
            'receipt_name' => (string) ($stored['receipt_name'] ?? ''),
            'receipt_address' => (string) ($stored['receipt_address'] ?? ''),
            'receipt_phone' => (string) ($stored['receipt_phone'] ?? ''),
            'receipt_footer' => $this->receiptFooter(),
            'paper_width' => $this->paperWidth(),
            'receipt_printer' => (string) ($stored['receipt_printer'] ?? ''),
            'delivery_note_printer' => (string) ($stored['delivery_note_printer'] ?? ''),
            'label_printer' => (string) ($stored['label_printer'] ?? ''),
            'label_printer_language' => $this->labelPrinterLanguage()->value,
            'is_qz_tray_enabled' => $this->isQzTrayEnabled(),
            'large_variance_threshold' => (string) ($this->largeVarianceThreshold()?->toScale(0, RoundingMode::HalfUp) ?? ''),
            'lock_sales_during_opname' => $this->isSalesLockedDuringOpname(),
            'auto_print_receipt' => $this->isReceiptPrintedAutomatically(),
            'selling_price_step' => $this->sellingPriceStep(),
            'vat_rate' => $this->vatRate()->toFloat(),
            'fixed_drawer_left_cash' => (string) ($this->fixedDrawerLeftCash() ?? ''),
            'is_auto_close_day_enabled' => $this->isDayClosedAutomatically(),
            'auto_close_day_time' => $this->autoCloseDayTime(),
        ];
    }

    /**
     * Saves the settings. A blank text is stored as nothing, so it falls back to its default. A setting that is left
     * out of `$settings` altogether is not touched: only sending it blank clears it, so a request that carries just
     * some settings cannot wipe the letterhead, the footer or the thresholds it never mentioned.
     *
     * The rows that do not exist yet are inserted first with `insertOrIgnore`: two first saves at the same moment would
     * otherwise both try to create the same key and one of them would fail on the unique key. The values are then
     * written as updates, so the audit trail keeps recording each change.
     *
     * @param  array{receipt_name?: string|null, receipt_address?: string|null, receipt_phone?: string|null, receipt_footer?: string|null, paper_width: int|string, receipt_printer?: string|null, delivery_note_printer?: string|null, label_printer?: string|null, label_printer_language?: string|null, is_qz_tray_enabled?: bool, large_variance_threshold?: string|int|float|null, lock_sales_during_opname: bool, auto_print_receipt: bool, selling_price_step?: string|int|null, vat_rate?: string|int|float|null, fixed_drawer_left_cash?: string|int|null, is_auto_close_day_enabled?: bool, auto_close_day_time?: string|null}  $settings
     */
    public function update(array $settings): void
    {
        DB::transaction(function () use ($settings): void {
            StoreSetting::query()->insertOrIgnore(array_map(
                fn (string $key): array => ['key' => $key, 'value' => null, 'created_at' => now(), 'updated_at' => now()],
                self::KEYS,
            ));

            foreach (array_filter(self::KEYS, fn (string $key): bool => array_key_exists($key, $settings)) as $key) {
                $value = $settings[$key];
                $value = is_bool($value) ? ($value ? '1' : '0') : (filled($value) ? trim((string) $value) : null);

                StoreSetting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
            }
        });

        $this->storedSettings = null;
    }

    private function printerNamed(string $key): ?string
    {
        $name = $this->stored()[$key] ?? null;

        return filled($name) ? $name : null;
    }

    /**
     * Read once per instance: a receipt or a till search asks for several settings in a row.
     *
     * @return array<string, string|null>
     */
    private function stored(): array
    {
        return $this->storedSettings ??= StoreSetting::query()->whereIn('key', self::KEYS)->pluck('value', 'key')->all();
    }
}
