<?php

declare(strict_types=1);

namespace Opencart\System\Engine {
    if (!class_exists(Controller::class, false)) {
        class Controller
        {
            public function __construct(protected object $registry)
            {
            }

            public function __get(string $key): mixed
            {
                return $this->registry->get($key);
            }

            public function __set(string $key, mixed $value): void
            {
                $this->registry->set($key, $value);
            }
        }
    }
    if (!class_exists(Model::class, false)) {
        class Model
        {
            public function __construct(protected object $registry)
            {
            }

            public function __get(string $key): mixed
            {
                return $this->registry->get($key);
            }
        }
    }
}

namespace Suawave\Tests\Support {
    final class Registry
    {
        private array $values = [];

        public function get(string $key): mixed
        {
            return $this->values[$key] ?? null;
        }

        public function set(string $key, mixed $value): void
        {
            $this->values[$key] = $value;
        }
    }

    final class Loader
    {
        public function __construct(private readonly Registry $registry, private readonly array $models)
        {
        }

        public function language(string $route): void
        {
        }

        public function model(string $route): void
        {
            $this->registry->set('model_' . str_replace('/', '_', $route), $this->models[$route]);
        }

        public array $views = [];

        public function view(string $route, array $data = []): string
        {
            $this->views[$route] = $data;
            return '';
        }

        public function controller(string $route): string
        {
            return '';
        }
    }

    final class Config
    {
        public function __construct(private readonly array $values)
        {
        }

        public function get(string $key): mixed
        {
            return $this->values[$key] ?? null;
        }
    }

    final class Language
    {
        public function __construct(private readonly array $texts)
        {
        }

        public function get(string $key): string
        {
            return $this->texts[$key] ?? $key;
        }
    }

    final class Response
    {
        public array $headers = [];
        public string $output = '';

        public function addHeader(string $header): void
        {
            $this->headers[] = $header;
        }

        public function setOutput(string $output): void
        {
            $this->output = $output;
        }
    }

    final class Log
    {
        public array $lines = [];

        public function write(string $line): void
        {
            $this->lines[] = $line;
        }
    }

    final class Session
    {
        public function __construct(public array $data)
        {
        }
    }

    final class Order
    {
        public array $history = [];
        public ?\Closure $onHistory = null;
        public string $currency = 'USD';
        public string $currencyValue = '1.00000000';
        public ?string $decimalPlace = '2';

        public function __construct(public int $statusId, public string $total)
        {
        }

        public function addHistory(int $orderId, int $statusId, string $comment = '', bool $notify = false): void
        {
            $this->history[] = ['order' => $orderId, 'status' => $statusId, 'comment' => $comment, 'notify' => $notify];
            $this->statusId = $statusId;
            if ($this->onHistory !== null) {
                ($this->onHistory)();
            }
        }

        public function row(): array
        {
            return ['total' => $this->total, 'currency_value' => $this->currencyValue, 'currency_code' => $this->currency, 'order_status_id' => (string) $this->statusId, 'decimal_place' => $this->decimalPlace];
        }
    }

    final class CheckoutModel
    {
        public int $schemaChecks = 0;
        public bool $schemaReady = true;

        public function __construct(private readonly Order $order)
        {
        }

        public function ensureSchema(): bool
        {
            $this->schemaChecks++;
            return $this->schemaReady;
        }

        public function getOrderAmounts(int $orderId): ?array
        {
            return [
                'total' => $this->order->total,
                'currency_value' => $this->order->currencyValue,
                'currency_code' => $this->order->currency,
                'order_status_id' => $this->order->statusId,
                'decimal_place' => $this->order->decimalPlace,
            ];
        }

        public function logoUrl(): string
        {
            return 'https://shop.example/extension/suawave/catalog/view/image/suawave.png';
        }
    }

    final class OrderDb
    {
        public array $queries = [];

        public function __construct(private readonly Order $order)
        {
        }

        public function query(string $sql): object
        {
            $this->queries[] = $sql;
            return (object) ['num_rows' => 1, 'row' => $this->order->row()];
        }

        public function escape(string $value): string
        {
            return addslashes($value);
        }

        public function countAffected(): int
        {
            return 1;
        }
    }
}
