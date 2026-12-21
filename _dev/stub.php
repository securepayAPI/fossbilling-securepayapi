<?php

// A stand-in for the parts of FOSSBilling 0.8.9 the adapter touches, written
// from FOSSBilling's source. Not shipped. It lets the adapter's own logic run
// without an installation; it does not prove FOSSBilling behaves this way.

declare(strict_types=1);

namespace Pimple {
    class Container implements \ArrayAccess
    {
        private array $items = [];

        public function offsetExists(mixed $key): bool
        {
            return isset($this->items[$key]);
        }

        public function offsetGet(mixed $key): mixed
        {
            return $this->items[$key];
        }

        public function offsetSet(mixed $key, mixed $value): void
        {
            $this->items[$key] = $value;
        }

        public function offsetUnset(mixed $key): void
        {
            unset($this->items[$key]);
        }
    }
}

namespace FOSSBilling {
    interface InjectionAwareInterface
    {
        public function setDi(\Pimple\Container $di): void;

        public function getDi(): ?\Pimple\Container;
    }

    class Tools
    {
        public static function normalizeBoolean(mixed $value): bool
        {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }
    }
}

namespace {
    function __trans(string $text, ?array $values = null): string
    {
        return $text;
    }

    class Payment_Exception extends Exception
    {
        public function __construct(string $message, ?array $values = null, int $code = 0)
        {
            parent::__construct($message, $code);
        }
    }

    class Payment_Transaction
    {
        public const TXTYPE_PAYMENT = 'payment';
    }

    #[AllowDynamicProperties]
    class Row
    {
        public function __construct(array $fields = [])
        {
            foreach ($fields as $k => $v) {
                $this->$k = $v;
            }
        }

        public function __get(string $name): mixed
        {
            return null;
        }
    }

    class Model_Transaction extends Row
    {
        public const STATUS_RECEIVED = 'received';
        public const STATUS_APPROVED = 'approved';
        public const STATUS_PROCESSING = 'processing';
        public const STATUS_PROCESSED = 'processed';
        public const STATUS_ERROR = 'error';
    }

    class Model_Invoice extends Row
    {
        public const STATUS_PAID = 'paid';
        public const STATUS_UNPAID = 'unpaid';
    }

    class Model_Client extends Row
    {
    }

    class Model_ClientBalance extends Row
    {
    }

    /** Rows in memory, with just enough of the query language the adapter uses. */
    class FakeDb
    {
        public array $tables = ['Transaction' => [], 'Invoice' => [], 'Client' => [], 'ClientBalance' => []];
        private array $next = [];

        public function add(string $type, array $fields): Row
        {
            $class = 'Model_' . $type;
            $row = new $class($fields);
            $row->id ??= $this->next[$type] = ($this->next[$type] ?? 0) + 1;
            $this->tables[$type][$row->id] = $row;

            return $row;
        }

        public function getExistingModelById(string $type, $id): Row
        {
            if (!isset($this->tables[$type][(int) $id])) {
                throw new Exception("$type $id not found");
            }

            return $this->tables[$type][(int) $id];
        }

        public function store(Row $row): int
        {
            return (int) $row->id;
        }

        public function find(string $type, string $sql, array $params = []): array
        {
            $limit = null;
            if (preg_match('/ LIMIT (\d+)\z/', $sql, $m)) {
                $limit = (int) $m[1];
                $sql = substr($sql, 0, -strlen($m[0]));
            }
            $desc = false;
            $by = 'id';
            if (str_ends_with($sql, ' ORDER BY id DESC')) {
                $desc = true;
                $sql = substr($sql, 0, -strlen(' ORDER BY id DESC'));
            } elseif (str_ends_with($sql, ' ORDER BY updated_at ASC')) {
                $by = 'updated_at';
                $sql = substr($sql, 0, -strlen(' ORDER BY updated_at ASC'));
            }
            $tests = [];
            foreach (explode(' AND ', $sql) as $part) {
                if (preg_match('/\A(\w+) = \?\z/', $part, $m)) {
                    $want = array_shift($params);
                    $tests[] = fn ($r) => (string) $r->{$m[1]} === (string) $want;
                } elseif (preg_match('/\A(\w+) > \?\z/', $part, $m)) {
                    $want = array_shift($params);
                    $tests[] = fn ($r) => (string) $r->{$m[1]} > (string) $want;
                } elseif (preg_match('/\A(\w+) < \?\z/', $part, $m)) {
                    $want = array_shift($params);
                    $tests[] = fn ($r) => (string) $r->{$m[1]} < (string) $want;
                } elseif (preg_match('/\A(\w+) IS NOT NULL\z/', $part, $m)) {
                    $tests[] = fn ($r) => $r->{$m[1]} !== null;
                } elseif (preg_match('/\A(\w+) IN \(\?, \?\)\z/', $part, $m)) {
                    $want = [array_shift($params), array_shift($params)];
                    $tests[] = fn ($r) => in_array($r->{$m[1]}, $want, true);
                } else {
                    throw new Exception("The stand-in does not know this condition: $part");
                }
            }
            $rows = array_values(array_filter($this->tables[$type], function ($r) use ($tests) {
                foreach ($tests as $t) {
                    if (!$t($r)) {
                        return false;
                    }
                }

                return true;
            }));
            usort($rows, fn ($a, $b) => $desc ? $b->$by <=> $a->$by : $a->$by <=> $b->$by);

            return $limit === null ? $rows : array_slice($rows, 0, $limit);
        }

        public function findOne(string $type, string $sql, array $params = []): ?Row
        {
            return $this->find($type, $sql, $params)[0] ?? null;
        }
    }

    class FakeLogger
    {
        public array $lines = [];

        public function error(string $format, ...$values): void
        {
            $this->lines[] = vsprintf($format, $values);
        }

        public function warning(string $format, ...$values): void
        {
            $this->lines[] = vsprintf($format, $values);
        }

        public function info(string $format, ...$values): void
        {
        }
    }

    class FakeInvoiceService
    {
        public bool $failPaying = false;

        public function __construct(private FakeDb $db)
        {
        }

        public function getTotalWithTax(Model_Invoice $invoice): float
        {
            return (float) $invoice->total;
        }

        public function isInvoiceTypeDeposit(Model_Invoice $invoice): bool
        {
            return (bool) $invoice->deposit;
        }

        public function approveInvoice(Model_Invoice $invoice, array $data): bool
        {
            $invoice->approved = true;

            return true;
        }

        /** As FOSSBilling does: with \$charge, each item's total is taken off the client's balance. */
        public function markAsPaid(Model_Invoice $invoice, $charge = true, $execute = false, bool $deferEvents = false): bool
        {
            if ($charge) {
                $this->db->add('ClientBalance', ['client_id' => $invoice->client_id, 'type' => 'invoice', 'rel_id' => (string) $invoice->id, 'amount' => -(float) $invoice->total]);
            }
            $invoice->executed = (bool) $execute;
            $invoice->status = Model_Invoice::STATUS_PAID;

            return true;
        }

        /** As FOSSBilling does: paid from the client's balance, when it covers the invoice. */
        public function payInvoiceWithCredits(Model_Invoice $invoice): bool
        {
            if ($this->failPaying) {
                throw new Exception('the database went away');
            }
            if (!$invoice->approved || $invoice->status === Model_Invoice::STATUS_PAID) {
                return true;
            }
            $balance = 0.0;
            foreach ($this->db->tables['ClientBalance'] as $row) {
                if ((int) $row->client_id === (int) $invoice->client_id) {
                    $balance += (float) $row->amount;
                }
            }
            if ($balance + 0.001 >= (float) $invoice->total) {
                $this->db->add('ClientBalance', ['client_id' => $invoice->client_id, 'type' => 'invoice', 'rel_id' => (string) $invoice->id, 'amount' => -(float) $invoice->total]);
                $invoice->status = Model_Invoice::STATUS_PAID;
            }

            return true;
        }
    }

    class FakeTransactionService
    {
        public bool $refuseClaim = false;

        public function __construct(private FakeDb $db)
        {
        }

        public function create(array $data): int
        {
            $row = $this->db->add('Transaction', [
                'gateway_id' => $data['gateway_id'] ?? null,
                'invoice_id' => $data['invoice_id'] ?? null,
                'txn_id' => $data['txn_id'] ?? null,
                'status' => Model_Transaction::STATUS_RECEIVED,
                'ipn' => json_encode([
                    'source' => $data['source'] ?? null,
                    'get' => $data['get'] ?? null,
                    'post' => $data['post'] ?? null,
                    'http_raw_post_data' => $data['http_raw_post_data'] ?? null,
                ]),
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return (int) $row->id;
        }

        public function claimForProcessing(int $id): bool
        {
            $row = $this->db->getExistingModelById('Transaction', $id);
            $stale = $row->status === Model_Transaction::STATUS_PROCESSING && (string) $row->updated_at <= date('Y-m-d H:i:s', time() - 600);
            if ($this->refuseClaim || !(in_array($row->status, [Model_Transaction::STATUS_RECEIVED, Model_Transaction::STATUS_ERROR], true) || $stale)) {
                return false;
            }
            $row->status = Model_Transaction::STATUS_PROCESSING;
            $row->updated_at = date('Y-m-d H:i:s');

            return true;
        }
    }

    class FakeClientService
    {
        public int $added = 0;

        public function __construct(private FakeDb $db)
        {
        }

        public bool $fail = false;

        public function addFunds($client, $amount, $description, array $data = []): bool
        {
            if ($this->fail) {
                throw new Exception('the database went away');
            }
            ++$this->added;
            $this->db->add('ClientBalance', ['client_id' => $client->id, 'type' => $data['type'] ?? 'gift', 'rel_id' => isset($data['rel_id']) ? (string) $data['rel_id'] : null, 'amount' => (string) $amount, 'description' => $description]);

            return true;
        }
    }
}
