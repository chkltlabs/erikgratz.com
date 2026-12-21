<?php

namespace App\Services\Banking;

use DateTimeImmutable;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

final class StatementParser
{
    /** @return array{rows: list<array>, balance: ?string, as_of: ?string, account: ?string} */
    public function parse(UploadedFile $file, bool $reverse = false): array
    {
        if ($file->getSize() > 2097152) {
            throw new DomainException('Choose a statement smaller than 2 MB.');
        }

        $text = $file->get();
        if (! is_string($text) || str_contains($text, "\0")) {
            throw new DomainException('Save the spreadsheet as CSV, or choose a Quicken file.');
        }
        $text = Str::replaceFirst("\xEF\xBB\xBF", '', $text);
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $result = match (strtolower($file->getClientOriginalExtension())) {
            'csv' => $this->csv($text, $reverse),
            'ofx', 'qfx', 'qbo' => $this->ofx($text),
            default => throw new DomainException('Use CSV, QFX, QBO or OFX. Save Excel sheets as CSV first.'),
        };
        if (count($result['rows']) === 0 || count($result['rows']) > 5000) {
            throw new DomainException('Choose a statement with 1 to 5,000 transactions.');
        }

        return $result;
    }

    private function csv(string $text, bool $reverse): array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $headers = array_map(fn (?string $value): string => Str::lower(trim((string) $value)), fgetcsv($stream, escape: '') ?: []);
        $index = function (array $names) use ($headers): ?int {
            foreach ($names as $name) {
                if (($position = array_search($name, $headers, true)) !== false) {
                    return $position;
                }
            }

            return null;
        };
        $date = $index(['posted date', 'post date', 'posting date', 'date', 'transaction date']);
        $description = $index(['description', 'transaction description', 'payee', 'name', 'merchant']);
        $amount = $index(['amount', 'transaction amount']);
        $debit = $index(['debit', 'withdrawal', 'withdrawals']);
        $credit = $index(['credit', 'deposit', 'deposits']);
        $currency = $index(['currency', 'currency code']);
        $account = $index(['account', 'account number', 'card no.', 'account #']);
        $identifier = $index(['transaction id', 'fitid']);
        if ($date === null || $description === null || ($amount === null && ($debit === null || $credit === null))) {
            throw new DomainException('CSV needs Date, Description and either Amount or Debit and Credit columns.');
        }

        $rows = [];
        $accountHash = null;
        while (($columns = fgetcsv($stream, escape: '')) !== false) {
            if ($columns === [null]) {
                continue;
            }
            if (count($rows) >= 5000) {
                throw new DomainException('Use at most 5,000 rows per import.');
            }
            $columns = array_map('trim', $columns);
            if (count($headers) !== count($columns) || ($currency !== null && $columns[$currency] !== 'USD')) {
                throw new DomainException('Check the number of CSV columns and use USD only.');
            }
            if ($account !== null) {
                $hash = hash_hmac('sha256', $columns[$account], config('app.key'));
                $accountHash ??= $hash;
                if ($accountHash !== $hash) {
                    throw new DomainException('Export one account at a time.');
                }
            }
            if ($amount !== null) {
                $value = $this->money($columns[$amount], $reverse);
            } else {
                if (($columns[$debit] === '') === ($columns[$credit] === '')) {
                    throw new DomainException('Each row must have exactly one debit or credit.');
                }
                $out = $columns[$debit] !== '';
                $value = $this->money(ltrim($columns[$out ? $debit : $credit], '+-'), $out);
            }

            $rows[] = $this->row($columns[$date], $columns[$description], $value, $identifier !== null ? $columns[$identifier] : '');
        }
        fclose($stream);

        return ['rows' => $rows, 'balance' => null, 'as_of' => null, 'account' => $accountHash];
    }

    /** Read literal OFX 1 SGML and OFX 2 leaf values without resolving XML entities. */
    private function ofx(string $text): array
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $text) || preg_match_all('/<(?:CC)?STMTRS>/i', $text) !== 1) {
            throw new DomainException('Choose a single account statement in OFX or Quicken format.');
        }
        $tag = static function (string $data, string $key): string {
            preg_match('/<'.$key.'>\s*([^<\r\n]*)/i', $data, $match);

            return html_entity_decode(trim($match[1] ?? ''), ENT_QUOTES | ENT_XML1, 'UTF-8');
        };
        if ($tag($text, 'CURDEF') !== 'USD') {
            throw new DomainException('Only USD statements are supported.');
        }
        $rows = [];
        $parts = preg_split('/<STMTTRN>/i', $text);
        array_shift($parts);
        foreach ($parts as $part) {
            $entry = preg_split('/<\/STMTTRN>|<\/BANKTRANLIST>/i', $part)[0];
            $rows[] = $this->row(
                substr($tag($entry, 'DTPOSTED'), 0, 8),
                $tag($entry, 'NAME') ?: $tag($entry, 'MEMO'),
                $this->money($tag($entry, 'TRNAMT')),
                $tag($entry, 'FITID')
            );
        }

        $ledger = preg_split('/<LEDGERBAL>/i', $text)[1] ?? '';
        $balance = $tag($ledger, 'BALAMT');
        $asOf = substr($tag($ledger, 'DTASOF'), 0, 8);
        $account = $tag($text, 'ACCTID');

        return [
            'rows' => $rows,
            'balance' => $balance !== '' && $asOf !== '' ? $this->money($balance, stripos($text, '<CCSTMTRS>') !== false) : null,
            'as_of' => $asOf !== '' ? $this->date($asOf) : null,
            'account' => $account === '' ? null : hash_hmac('sha256', $account, config('app.key')),
            'kind' => stripos($text, '<CCSTMTRS>') !== false ? 'card' : 'account',
        ];
    }

    private function row(string $date, string $description, string $amount, string $id): array
    {
        if ($description === '' || strlen($description) > 1024) {
            throw new DomainException('Every row needs a description of up to 1,024 bytes.');
        }

        return ['posted' => $this->date($date), 'description' => $description, 'amount' => $amount, 'reference' => $id];
    }

    private function date(string $value): string
    {
        foreach (['Y-m-d', 'n/j/Y', 'n/j/y', 'Ymd'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($date && ! DateTimeImmutable::getLastErrors() && $date->format('Y') >= 1971 && $date->format('Y') <= 2037) {
                return $date->format('Y-m-d');
            }
        }

        throw new DomainException('Use valid posting dates such as 2026-03-15 or 3/15/2026.');
    }

    private function money(string $value, bool $reverse = false): string
    {
        $value = preg_replace('/^\((.+)\)$/', '-$1', trim($value));
        if (! preg_match('/^([+-]?)\$?(\d{1,13}|\d{1,3}(?:,\d{3}){1,4})(?:\.(\d{1,2})0*)?$/D', $value, $parts)) {
            throw new DomainException('An amount is invalid. Check the decimal places and currency.');
        }
        $whole = str_replace(',', '', $parts[2]);
        if (strlen($whole) > 13) {
            throw new DomainException('An amount is too large.');
        }
        $cents = (int) $whole * 100 + (int) str_pad($parts[3] ?? '', 2, '0');

        return ($cents && (($parts[1] === '-') !== $reverse) ? '-' : '').intdiv($cents, 100).'.'.sprintf('%02d', $cents % 100);
    }
}
