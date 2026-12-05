<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

require_once __DIR__ . '/SupabaseRestException.php';

final class DrrmReliefGoodsValidationException extends RuntimeException {}

final class DrrmReliefGoodsService
{
    private const HISTORY_PAGE_SIZE = 25;
    private const STATUSES = ['PREPARED', 'RELEASED', 'RECEIVED', 'CANCELLED'];
    private const MAX_STORED_QUANTITY = 99999999999.999;

    public function __construct(private readonly DrrmDataStoreInterface $client) {}

    public function inventory(): array
    {
        return $this->client->get('relief_items', ['select' => 'id,item_name,category,unit,current_stock,reorder_level,updated_at', 'is_active' => 'eq.true', 'order' => 'item_name.asc']);
    }
    public function historyItems(): array
    {
        return $this->client->get('relief_items', ['select' => 'id,item_name,unit', 'order' => 'item_name.asc,id.asc']);
    }
    public function destinations(): array
    {
        return [
            'barangays' => $this->client->get('barangays', ['select' => 'barangay_id,name', 'order' => 'name.asc']),
            'evacuation_centers' => $this->client->get('evacuation_centers', ['select' => 'evacuation_center_id,name', 'order' => 'name.asc']),
        ];
    }
    public function distributions(): array
    {
        return $this->client->get('relief_distributions', ['select' => 'id,destination_type,barangay_id,evacuation_center_id,status,notes,distributed_at,responsible_user_reference,relief_distribution_items(id,quantity,relief_item_id,relief_items(item_name,unit))', 'order' => 'distributed_at.desc', 'limit' => 100]);
    }
    public function history(array $filters): array
    {
        $query = [
            'select' => 'id,destination_type,barangay_id,evacuation_center_id,status,notes,location,distributed_at,created_at,'
                . 'responsible_user_reference,released_by_name,received_at,received_by_reference,received_by_name,receiving_entity,'
                . 'barangay:barangays(name),center:evacuation_centers(name),'
                . 'relief_distribution_items(id,quantity,relief_item_id,relief_items(item_name,unit))',
            'order' => 'distributed_at.desc,id.desc',
            'limit' => self::HISTORY_PAGE_SIZE + 1,
        ];
        foreach ($filters as $key => $value) {
            if (!in_array($key, ['reference', 'barangay_id', 'status', 'relief_item_id', 'date_from', 'date_to', 'page'], true)
                || !is_string($value) || strlen($value) > 64) {
                throw new DrrmReliefGoodsValidationException('Invalid distribution history filters.');
            }
        }
        $page = $filters['page'] ?? '1';
        if (preg_match('/^[1-9][0-9]{0,5}$/D', $page) !== 1) {
            throw new DrrmReliefGoodsValidationException('Choose a valid history page.');
        }
        $page = (int) $page;
        $query['offset'] = ($page - 1) * self::HISTORY_PAGE_SIZE;

        $reference = strtolower(trim($filters['reference'] ?? ''));
        if ($reference !== '') {
            $id = str_starts_with($reference, 'rel-') ? substr($reference, 4) : $reference;
            $query['id'] = 'eq.' . $this->uuid($id, 'Enter a complete distribution number.');
        }
        if (($filters['barangay_id'] ?? '') !== '') {
            $query['barangay_id'] = 'eq.' . $this->uuid($filters['barangay_id'], 'Choose a valid barangay.');
        }
        if (($filters['status'] ?? '') !== '') {
            if (!in_array($filters['status'], self::STATUSES, true)) {
                throw new DrrmReliefGoodsValidationException('Choose a valid distribution status.');
            }
            $query['status'] = 'eq.' . $filters['status'];
        }
        if (($filters['relief_item_id'] ?? '') !== '') {
            $query['select'] .= ',matching_items:relief_distribution_items!inner(id)';
            $query['matching_items.relief_item_id'] = 'eq.' . $this->uuid($filters['relief_item_id'], 'Choose a valid relief item.');
        }
        $from = $this->historyDate($filters['date_from'] ?? '');
        $to = $this->historyDate($filters['date_to'] ?? '');
        if ($from !== null && $to !== null && $from > $to) {
            throw new DrrmReliefGoodsValidationException('Choose history dates in chronological order.');
        }
        $utc = new DateTimeZone('UTC');
        $dates = array_filter([
            $from === null ? null : 'distributed_at.gte.' . $from->setTimezone($utc)->format(DATE_ATOM),
            $to === null ? null : 'distributed_at.lt.' . $to->modify('+1 day')->setTimezone($utc)->format(DATE_ATOM),
        ]);
        if ($dates !== []) {
            $query['and'] = '(' . implode(',', $dates) . ')';
        }

        $rows = $this->client->get('relief_distributions', $query);
        $hasNext = count($rows) > self::HISTORY_PAGE_SIZE;
        $rows = array_slice($rows, 0, self::HISTORY_PAGE_SIZE);
        $servings = $this->recordedServings(array_column($rows, 'id'));
        foreach ($rows as &$row) {
            $row['distribution_number'] = self::distributionNumber($row['id']);
            // The unique (beneficiary_id, distribution_id) pair makes each serving
            // a distinct recorded household within this individual distribution.
            $row['recorded_servings'] = in_array($row['status'], ['RELEASED', 'RECEIVED'], true)
                ? ($servings[$row['id']] ?? 0)
                : null;
        }
        unset($row);
        return ['rows' => $rows, 'page' => $page, 'has_next' => $hasNext];
    }

    private function recordedServings(array $distributionIds): array
    {
        if ($distributionIds === []) {
            return [];
        }
        // P3/P5 count the same assistance links. Read just their IDs and parent IDs.
        $query = [
            'select' => 'id,distribution_id',
            'distribution_id' => 'in.(' . implode(',', $distributionIds) . ')',
            'order' => 'id.asc',
            'limit' => 500,
        ];
        $counts = [];
        while (($rows = $this->client->get('relief_distribution_beneficiaries', $query)) !== []) {
            foreach ($rows as $row) {
                $id = $row['distribution_id'];
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
            $query['id'] = 'gt.' . $rows[array_key_last($rows)]['id'];
        }
        return $counts;
    }

    private function historyDate(string $input): ?DateTimeImmutable
    {
        if ($input === '') {
            return null;
        }
        $date = preg_match('/^(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $input) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $input, new DateTimeZone('Asia/Manila'))
            : false;
        if ($date === false || $date->format('Y-m-d') !== $input || $input === '9999-12-31') {
            throw new DrrmReliefGoodsValidationException('Enter a valid history date.');
        }
        return $date;
    }

    private static function distributionNumber(string $id): string
    {
        return 'REL-' . strtoupper($id);
    }
    public function beneficiaries(): array
    {
        return $this->client->get('relief_beneficiaries', ['select' => 'id,household_head_name,barangay_id,household_size,contact_number,location_notes,registration_notes,created_at,created_by_reference,relief_distribution_beneficiaries(id,distribution_id,served_at,served_by_reference,notes,relief_distributions(id,destination_type,barangay_id,evacuation_center_id,distributed_at,status),relief_distribution_beneficiary_items(quantity_received,distribution_item_id,relief_distribution_items(relief_item_id,relief_items(item_name,unit))))', 'order' => 'created_at.desc', 'limit' => 200]);
    }
    public function beneficiaryDestinations(): array
    {
        return $this->client->get('barangays', ['select' => 'barangay_id,name', 'order' => 'name.asc']);
    }
    public function beneficiarySummary(array $beneficiaries): array
    {
        $served = 0; $people = 0;
        foreach ($beneficiaries as $beneficiary) {
            $people += (int) ($beneficiary['household_size'] ?? 0);
            if (!empty($beneficiary['relief_distribution_beneficiaries'])) $served++;
        }
        return ['registered_households' => count($beneficiaries), 'served_households' => $served, 'not_yet_served' => count($beneficiaries) - $served, 'people_represented' => $people];
    }
    public function summary(array $inventory, array $distributions): array
    {
        $low = 0; $available = 0;
        foreach ($inventory as $item) {
            $stock = (float) ($item['current_stock'] ?? 0);
            if ($stock > 0) {
                $available++;
                if ($stock <= (float) ($item['reorder_level'] ?? 0)) $low++;
            }
        }
        return ['total_items' => count($inventory), 'available_items' => $available, 'low_stock_items' => $low, 'total_distributions' => count($distributions)];
    }
    public function receive(array $input, string $actor): array
    {
        $itemId = $this->uuid($input['item_id'] ?? null, 'Relief item is required.');
        $quantity = $this->positiveQuantity($input['quantity'] ?? null);
        return $this->rpc('receive_relief_stock', ['p_item_id' => $itemId, 'p_quantity' => $quantity, 'p_actor_reference' => $actor, 'p_source' => $this->optionalText($input['source'] ?? null, 180), 'p_reference_note' => $this->optionalText($input['reference_note'] ?? null, 500)]);
    }
    public function createItem(array $input): array
    {
        $name = $this->requiredText($input['item_name'] ?? null, 180, 'Item name is required.');
        $category = $this->requiredText($input['category'] ?? null, 100, 'Category is required.');
        $unit = $this->requiredText($input['unit'] ?? null, 40, 'Unit is required.');
        $reorderLevel = $input['reorder_level'] ?? 0;
        if (!is_numeric($reorderLevel) || !is_finite((float) $reorderLevel) || (float) $reorderLevel < 0) {
            throw new DrrmReliefGoodsValidationException('Reorder level must be a finite, nonnegative quantity.');
        }
        $roundedLevel = number_format((float) $reorderLevel, 3, '.', '');
        if ((float) $roundedLevel > self::MAX_STORED_QUANTITY) {
            throw new DrrmReliefGoodsValidationException('Reorder level exceeds the inventory quantity limit.');
        }
        $created = $this->client->post('relief_items', ['item_name' => $name, 'category' => $category, 'unit' => $unit, 'reorder_level' => $roundedLevel], ['select' => 'id,item_name,category,unit,current_stock,reorder_level,updated_at']);
        if (count($created) !== 1 || !is_array($created[0])) throw new RuntimeException('Item was not created.');
        return $created[0];
    }
    public function registerBeneficiary(array $input, string $actor): array
    {
        $name = $this->requiredText($input['household_head_name'] ?? null, 180, 'Household head name is required.');
        $barangayId = $this->uuid($input['barangay_id'] ?? null, 'Barangay is required.');
        $householdSize = $input['household_size'] ?? null;
        if (filter_var($householdSize, FILTER_VALIDATE_INT) === false || (int) $householdSize < 1 || (int) $householdSize > 1000) throw new DrrmReliefGoodsValidationException('Household size must be a positive whole number.');
        $created = $this->client->post('relief_beneficiaries', ['household_head_name' => $name, 'barangay_id' => $barangayId, 'household_size' => (int) $householdSize, 'contact_number' => $this->optionalText($input['contact_number'] ?? null, 40), 'location_notes' => $this->optionalText($input['location_notes'] ?? null, 1000), 'registration_notes' => $this->optionalText($input['registration_notes'] ?? null, 2000), 'created_by_reference' => $actor], ['select' => 'id,household_head_name,barangay_id,household_size,contact_number,location_notes,registration_notes,created_at,created_by_reference']);
        if (count($created) !== 1 || !is_array($created[0])) throw new RuntimeException('Beneficiary was not registered.');
        return $created[0];
    }
    public function recordAssistance(array $input, string $actor): array
    {
        $beneficiaryId = $this->uuid($input['beneficiary_id'] ?? null, 'Beneficiary is required.');
        $distributionId = $this->uuid($input['distribution_id'] ?? null, 'Released distribution is required.');
        $distribution = $this->client->get('relief_distributions', ['select' => 'id,status,relief_distribution_items(id,quantity)', 'id' => 'eq.' . $distributionId, 'limit' => 2]);
        if (count($distribution) !== 1 || !in_array($distribution[0]['status'] ?? null, ['RELEASED', 'RECEIVED'], true)) {
            throw new DrrmReliefGoodsValidationException('Only released or received distributions can record assistance.');
        }
        $existing = $this->client->get('relief_distribution_beneficiaries', ['select' => 'id', 'beneficiary_id' => 'eq.' . $beneficiaryId, 'distribution_id' => 'eq.' . $distributionId, 'limit' => 1]);
        if ($existing !== []) throw new DrrmReliefGoodsValidationException('Beneficiary already recorded for this distribution.');
        $items = $input['items'] ?? null;
        if (!is_array($items) || $items === []) throw new DrrmReliefGoodsValidationException('At least one received item is required.');
        $releasedItems = array_fill_keys(array_column($distribution[0]['relief_distribution_items'] ?? [], 'id'), true);
        $validatedItems = [];
        foreach ($items as $item) {
            if (!is_array($item)) throw new DrrmReliefGoodsValidationException('Invalid received item.');
            $distributionItemId = $this->uuid($item['distribution_item_id'] ?? null, 'Received item is required.');
            $quantity = $this->positiveQuantity($item['quantity_received'] ?? null);
            if (!isset($releasedItems[$distributionItemId])) throw new DrrmReliefGoodsValidationException('Received item is not part of the selected distribution.');
            if (isset($validatedItems[$distributionItemId])) {
                throw new DrrmReliefGoodsValidationException('List each received item once.');
            }
            $validatedItems[$distributionItemId] = ['distribution_item_id' => $distributionItemId, 'quantity_received' => $quantity];
        }
        // The RPC checks the cumulative allocation under lock using exact numeric arithmetic.
        return $this->rpc('record_relief_beneficiary_assistance', ['p_beneficiary_id' => $beneficiaryId, 'p_distribution_id' => $distributionId, 'p_served_by_reference' => $actor, 'p_notes' => $this->optionalText($input['notes'] ?? null, 2000), 'p_items' => array_values($validatedItems)]);
    }
    public function release(array $input, string $actor, ?string $actorName = null): array
    {
        $type = $input['destination_type'] ?? null;
        $type = is_string($type) ? strtoupper(trim($type)) : '';
        if (!in_array($type, ['BARANGAY', 'EVACUATION_CENTER'], true)) throw new DrrmReliefGoodsValidationException('Destination is required.');
        $destinationId = $this->uuid($input['destination_id'] ?? null, 'Destination is required.');
        $items = $input['items'] ?? null;
        if (!is_array($items) || $items === []) throw new DrrmReliefGoodsValidationException('At least one relief item is required.');
        $validated = [];
        foreach ($items as $item) {
            if (!is_array($item)) throw new DrrmReliefGoodsValidationException('Invalid relief item.');
            $id = $this->uuid($item['item_id'] ?? null, 'Relief item is required.');
            if (isset($validated[$id])) {
                throw new DrrmReliefGoodsValidationException('List each relief item once.');
            }
            $validated[$id] = ['item_id' => $id, 'quantity' => $this->positiveQuantity($item['quantity'] ?? null)];
        }
        $result = $this->rpc('release_relief_distribution', [
            'p_client_reference' => $this->reference($input['client_reference'] ?? null),
            'p_destination_type' => $type,
            'p_destination_id' => $destinationId,
            'p_notes' => $this->optionalText($input['notes'] ?? null, 2000),
            'p_actor_reference' => $actor,
            'p_items' => array_values($validated),
            'p_location' => $this->siteText($input['location'] ?? null, false),
            'p_released_by_name' => $actorName,
        ]);
        $result['distribution_number'] = self::distributionNumber($result['distribution_id']);
        return $result;
    }

    public function confirmReceipt(array $input, string $actor, ?string $actorName = null): array
    {
        return $this->rpc('confirm_relief_distribution_receipt', [
            'p_distribution_id' => $this->uuid($input['distribution_id'] ?? null, 'Distribution is required.'),
            'p_actor_reference' => $actor,
            'p_actor_name' => $actorName,
            'p_receiving_entity' => $this->siteText($input['receiving_entity'] ?? null, true),
        ]);
    }

    private function siteText(mixed $value, bool $entity): ?string
    {
        if (!$entity && ($value === null || $value === '')) {
            return null;
        }
        if (!is_string($value) || preg_match('/^.{1,240}$/uD', trim($value)) !== 1 || preg_match('/[<>\p{Cc}]/u', $value) !== 0) {
            throw new DrrmReliefGoodsValidationException($entity
                ? 'Enter a receiving organization or representative of up to 240 characters, on one line.'
                : 'Enter a street or distribution location of up to 240 characters, on one line.');
        }
        return trim($value);
    }
    private function rpc(string $function, array $payload): array
    {
        try {
            $result = $this->client->rpc($function, $payload);
        } catch (SupabaseRestException $exception) {
            $message = match ($exception->sqlState()) {
                'RG001' => 'Insufficient stock.',
                'RG002' => 'Relief item not found.',
                'RG003' => 'Destination not found.',
                'RG004' => 'This release request was already used with different details. Check Distribution Records.',
                'RG005' => 'Only released distributions can be confirmed.',
                'RG006' => 'Receipt has already been confirmed.',
                'RG007' => 'Invalid relief item quantity or duplicate item.',
                'RG008' => 'Inventory balance is invalid. Contact an administrator.',
                'RG009' => 'Receiving this quantity would exceed the inventory balance limit.',
                'RG011' => 'Allocated quantity exceeds the remaining released quantity.',
                'RG012' => 'Beneficiary already recorded for this distribution.',
                default => null,
            };
            if ($message !== null) {
                throw new DrrmReliefGoodsValidationException($message);
            }
            throw $exception;
        }
        if (isset($result[0]) && is_array($result[0])) return $result[0];
        return $result;
    }
    private function uuid(mixed $value, string $message): string
    {
        if (!is_string($value) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value) !== 1) throw new DrrmReliefGoodsValidationException($message);
        return strtolower($value);
    }
    private function positiveQuantity(mixed $value): string
    {
        if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0.001 || (float) $value > 1000000000) {
            throw new DrrmReliefGoodsValidationException('Quantity must be between 0.001 and 1,000,000,000.');
        }
        $quantity = number_format((float) $value, 3, '.', '');
        if ((float) $quantity !== (float) $value) {
            throw new DrrmReliefGoodsValidationException('Use up to three decimal places for quantity.');
        }
        return $quantity;
    }
    private function optionalText(mixed $value, int $max): ?string
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || trim($value) === '' || strlen($value) > $max || preg_match('/[<>]/', $value) === 1) throw new DrrmReliefGoodsValidationException('Invalid text value.');
        return trim($value);
    }
    private function requiredText(mixed $value, int $max, string $message): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > $max || preg_match('/[<>]/', $value) === 1) throw new DrrmReliefGoodsValidationException($message);
        return trim($value);
    }
    private function reference(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9_-]{16,100}$/D', $value) !== 1) throw new DrrmReliefGoodsValidationException('A valid request reference is required.');
        return $value;
    }
}
