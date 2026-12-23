<?php

namespace Fleetbase\ExtendedServiceRates\Tests\Support;

use Fleetbase\ExtendedServiceRates\Orders\QuotePricer;
use Fleetbase\ExtendedServiceRates\Orders\RatingSubject;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Fake Fleet-Ops tables (the columns the extension uses, as in Fleet-Ops' migrations) and small
 * stand-ins for its ServiceQuote, ServiceQuoteItem and Order models, which are not installed.
 */
final class FleetOpsDoubles
{
    public const QUOTE = DoubleQuote::class;

    public const ITEM = DoubleItem::class;

    public const ORDER = DoubleOrder::class;

    public static function tables(): void
    {
        DoubleOrder::$failPurchase      = false;
        DoubleOrder::$purchases         = [];
        DoubleOrder::$distanceRefreshed = [];
        DoubleOrder::$failDistance      = false;
        Schema::table('orders', static function (Blueprint $table): void {
            $table->string('payload_uuid', 191)->nullable();
            $table->string('purchase_rate_uuid', 191)->nullable();
            $table->integer('distance')->nullable();
            $table->json('meta')->nullable();
        });
        Schema::create('entities', static function (Blueprint $table): void {
            $table->string('uuid', 191)->nullable();
            $table->string('payload_uuid', 191)->nullable();
            $table->string('company_uuid', 191)->nullable();
            $table->string('type')->nullable();
            $table->string('weight')->nullable();
            $table->string('weight_unit')->nullable();
            $table->string('length')->nullable();
            $table->string('width')->nullable();
            $table->string('height')->nullable();
            $table->string('dimensions_unit')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->integer('id', true);
        });
        Schema::create('service_quotes', static function (Blueprint $table): void {
            $table->string('uuid', 191)->nullable();
            $table->string('public_id', 191)->nullable();
            $table->string('request_id', 191)->nullable();
            $table->string('company_uuid', 191)->nullable();
            $table->string('service_rate_uuid', 191)->nullable();
            $table->bigInteger('amount')->nullable();
            $table->string('currency')->nullable();
            $table->json('meta')->nullable();
            $table->string('expired_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('purchase_rates', static function (Blueprint $table): void {
            $table->string('uuid', 191)->nullable();
            $table->string('company_uuid', 191)->nullable();
            $table->string('service_quote_uuid', 191)->nullable();
            $table->json('meta')->nullable();
        });
        Schema::create('service_quote_items', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('uuid', 191)->nullable();
            $table->string('service_quote_uuid', 191)->nullable();
            $table->string('amount')->nullable();
            $table->string('currency')->nullable();
            $table->string('details')->nullable();
            $table->string('code', 191)->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $entities
     */
    public static function order(string $company, array $order = [], array $entities = []): string
    {
        $uuid    = Database::order($company);
        $payload = 'payload-' . $company;
        Capsule::table('orders')->where('uuid', $uuid)->update(array_merge(['payload_uuid' => $payload], $order));
        foreach ($entities as $entity) {
            Capsule::table('entities')->insert(array_merge(
                ['uuid' => (string) Str::uuid(), 'payload_uuid' => $payload, 'company_uuid' => Database::company($company)],
                $entity,
            ));
        }

        return $uuid;
    }

    public static function subject(string $company = 'a', bool $purchased = false): RatingSubject
    {
        return new RatingSubject(Database::company($company), Database::order($company), null, true, null, null, null, [], [], $purchased);
    }

    /**
     * @return array<string, mixed>
     */
    public static function priced(int $unit = 2700): array
    {
        $line = ['product' => 'p', 'billing_code' => 'BASE', 'name' => 'Base', 'quantity' => 2, 'unit_amount' => $unit, 'amount' => 2 * $unit, 'sources' => []];

        return [
            'status'  => 'priced',
            'quote'   => ['currency' => 'USD', 'total' => 2 * $unit, 'lines' => [$line], 'notes' => [], 'meta' => []],
            'profile' => 'main',
            'version' => 3,
            'source'  => ['default' => true],
        ];
    }

    /**
     * @param \Closure(RatingSubject): array<string, mixed> $price
     */
    public static function pricer(\Closure $price): QuotePricer
    {
        return new class($price) implements QuotePricer {
            public int $calls = 0;

            public function __construct(private readonly \Closure $price)
            {
            }

            public function price(RatingSubject $subject): array
            {
                $this->calls++;

                return ($this->price)($subject);
            }
        };
    }
}

/** @property string $uuid */
abstract class DoubleModel extends Model
{
    protected $guarded = [];

    public function getConnectionName(): string
    {
        return 'sqlite';
    }

    protected static function booted(): void
    {
        static::creating(static function (Model $model): void {
            $model->setAttribute('uuid', (string) Str::uuid());
        });
    }
}

final class DoubleQuote extends DoubleModel
{
    protected $table = 'service_quotes';

    protected $casts = ['meta' => 'array'];

    protected static function booted(): void
    {
        parent::booted();
        static::creating(static fn (Model $model) => $model->setAttribute('public_id', 'quote_' . Str::random(6)));
        // Fleet-Ops' ExpiryScope: expired quotes are invisible
        static::addGlobalScope('expiry', static function ($query): void {
            $query->where(static fn ($q) => $q->where('expired_at', '>', date('Y-m-d H:i:s'))->orWhereNull('expired_at'));
        });
    }
}

final class DoubleItem extends DoubleModel
{
    protected $table = 'service_quote_items';
}

final class DoubleOrder extends DoubleModel
{
    public static bool $failPurchase = false;

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public static array $purchases = [];

    /** @var list<string> */
    public static array $distanceRefreshed = [];

    public static bool $failDistance = false;

    public static ?object $stops = null;

    public function getPayloadAttribute(): ?object
    {
        return self::$stops;
    }

    public $timestamps = false;

    protected $primaryKey = 'uuid';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $table = 'orders';

    public function setDistanceAndTime(): self
    {
        if (self::$failDistance) {
            throw new \RuntimeException('distance failed');
        }
        self::$distanceRefreshed[] = (string) $this->uuid;

        return $this;
    }

    public function purchaseServiceQuote(DoubleQuote $quote, array $meta = []): bool
    {
        if (self::$failPurchase) {
            throw new \RuntimeException('purchase failed');
        }
        self::$purchases[] = [(string) $quote->uuid, $meta];

        $rate = 'rate-' . Str::random(4);
        $this->getConnection()->table('purchase_rates')->insert(['uuid' => $rate, 'company_uuid' => $this->company_uuid, 'service_quote_uuid' => $quote->uuid]);

        return $this->update(['purchase_rate_uuid' => $rate]);
    }
}
