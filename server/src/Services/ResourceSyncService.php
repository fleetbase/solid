<?php

namespace Fleetbase\Solid\Services;

use EasyRdf\Graph;
use EasyRdf\Literal;
use EasyRdf\RdfNamespace;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\Solid\Exceptions\PodException;
use Fleetbase\Solid\Models\SolidIdentity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Exports the organization's Fleet-Ops records to a pod, one Turtle document per record.
 *
 * Records land in `<target>/<type>/<public_id>.ttl`; exporting again overwrites the same
 * documents, so it is safe to repeat. The Turtle is built with EasyRdf rather than by string
 * concatenation: the earlier hand-written escaping turned `\"` into `\\"` (invalid Turtle) and
 * typed any numeric-looking string, a phone number included, as an xsd:integer.
 */
class ResourceSyncService
{
    /** Fleetbase vocabulary the exported documents use (unchanged since v0.0.5, so older exports match). */
    public const NS = 'http://fleetbase.io/ns/';

    /** The records that can be exported: type => [model, RDF class, label]. */
    public const RESOURCE_TYPES = [
        'vehicles' => [Vehicle::class, 'Vehicle', 'Vehicles'],
        'drivers'  => [Driver::class, 'Driver', 'Drivers'],
        'contacts' => [Contact::class, 'Contact', 'Contacts'],
        'orders'   => [Order::class, 'Order', 'Orders'],
    ];

    /** What lets a user export at all. */
    public const EXPORT_PERMISSION = 'solid export pod';

    /** What a user needs, besides EXPORT_PERMISSION, to export each type: the right to list it. */
    public const LIST_PERMISSIONS = [
        'vehicles' => 'fleet-ops list vehicle',
        'drivers'  => 'fleet-ops list driver',
        'contacts' => 'fleet-ops list contact',
        'orders'   => 'fleet-ops list order',
    ];

    /** Most records of one type exported in a single request. */
    public const MAX_PER_TYPE = 1000;

    public function __construct(protected PodService $pods)
    {
    }

    /**
     * @param list<string> $resourceTypes
     *
     * `failed_reasons` holds, per type, the message of the first record that could not be
     * written, so the console can say why rather than only how many
     *
     * @return array{exported: array<string, int>, failed: array<string, int>, failed_reasons: array<string, string>, skipped: array<string, int>, errors: array<string, string>, total: int}
     */
    public function importResources(SolidIdentity $identity, string $targetUrl, array $resourceTypes, string $companyUuid): array
    {
        if ($companyUuid === '') {
            throw new PodException('No organization is selected. Switch to an organization and try again.', 422);
        }

        $result = ['exported' => [], 'failed' => [], 'failed_reasons' => [], 'skipped' => [], 'errors' => [], 'total' => 0];

        foreach (array_unique($resourceTypes) as $type) {
            if (!isset(self::RESOURCE_TYPES[$type])) {
                continue;
            }

            [$modelClass] = self::RESOURCE_TYPES[$type];
            $containerUrl = rtrim($targetUrl, '/') . '/' . $type . '/';
            $exported     = 0;
            $failed       = 0;

            try {
                $query = $modelClass::where('company_uuid', $companyUuid)->orderBy('created_at');
                $count = (clone $query)->count();

                if ($count > 0) {
                    $this->pods->ensureContainer($identity, $containerUrl);
                }

                foreach ($query->limit(self::MAX_PER_TYPE)->cursor() as $record) {
                    try {
                        $documentUrl = $containerUrl . rawurlencode((string) $record->public_id) . '.ttl';
                        $this->pods->putTurtle($identity, $documentUrl, $this->toTurtle($type, $record, $documentUrl));
                        $exported++;
                    } catch (\Throwable $e) {
                        $failed++;
                        $result['failed_reasons'][$type] ??= $e instanceof PodException ? $e->getMessage() : 'The Solid server could not be reached.';
                        Log::warning('[Solid] A record could not be exported.', ['type' => $type, 'id' => $record->public_id, 'error' => $e->getMessage()]);
                    }
                }

                if ($count > self::MAX_PER_TYPE) {
                    $result['skipped'][$type] = $count - self::MAX_PER_TYPE;
                }
            } catch (\Throwable $e) {
                $result['errors'][$type] = $e->getMessage();
            }

            $result['exported'][$type] = $exported;
            if ($failed > 0) {
                $result['failed'][$type] = $failed;
            }
            $result['total'] += $exported;
        }

        return $result;
    }

    /**
     * The types a user may export: every type for a system administrator; otherwise none
     * without EXPORT_PERMISSION, and with it those whose list permission they have.
     *
     * @param callable(string): bool $can whether the user has a permission
     *
     * @return list<string>
     */
    public static function permittedTypes(callable $can, bool $isAdmin): array
    {
        $types = array_keys(self::RESOURCE_TYPES);
        if ($isAdmin) {
            return $types;
        }
        if (!$can(self::EXPORT_PERMISSION)) {
            return [];
        }

        return array_values(array_filter($types, static fn (string $type) => $can(self::LIST_PERMISSIONS[$type])));
    }

    /**
     * How many records of each type the organization has, for the export dialog.
     *
     * @return array<string, int>
     */
    public function counts(string $companyUuid): array
    {
        $counts = [];
        foreach (self::RESOURCE_TYPES as $type => [$modelClass]) {
            $counts[$type] = $companyUuid === '' ? 0 : $modelClass::where('company_uuid', $companyUuid)->count();
        }

        return $counts;
    }

    /**
     * One record as a Turtle document about `<http://fleetbase.io/ns/<type>/<public_id>>`,
     * the subject earlier versions used.
     */
    public function toTurtle(string $type, Model $record, string $documentUrl): string
    {
        // Without a registered prefix EasyRdf writes `ns0:`, which tells a reader of the
        // document nothing about where the terms come from.
        RdfNamespace::set('fleetbase', self::NS);

        $graph   = new Graph($documentUrl);
        $subject = $graph->resource(self::NS . $type . '/' . rawurlencode((string) $record->public_id));

        $subject->addType(self::NS . self::RESOURCE_TYPES[$type][1]);
        $subject->addLiteral(self::NS . 'id', (string) $record->public_id);

        foreach ($this->properties($type, $record) as $property => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $subject->add(self::NS . $property, $this->literal($value));
        }

        return $graph->serialise('turtle');
    }

    /**
     * @return array<string, mixed>
     */
    protected function properties(string $type, Model $record): array
    {
        $common = [
            'created_at' => $record->created_at,
            'updated_at' => $record->updated_at,
        ];

        return match ($type) {
            'vehicles' => [
                'name'         => $record->display_name,
                'make'         => $record->make,
                'model'        => $record->model,
                'year'         => $record->year,
                'vin'          => $record->vin,
                'plate_number' => $record->plate_number,
                'status'       => $record->status,
            ] + $common,
            'drivers' => [
                'name'           => $record->name,
                'email'          => $record->email,
                'phone'          => $record->phone,
                'license_number' => $record->drivers_license_number,
                'status'         => $record->status,
            ] + $common,
            'contacts' => [
                'name'  => $record->name,
                'email' => $record->email,
                'phone' => $record->phone,
                'type'  => $record->type,
            ] + $common,
            'orders' => [
                'tracking_number' => $record->tracking,
                'status'          => $record->status,
                'type'            => $record->type,
                'scheduled_at'    => $record->scheduled_at,
            ] + $common,
            default => $common,
        };
    }

    /**
     * Strings stay strings (a phone number or VIN is never a number), real integers and
     * dates get their XSD type.
     */
    protected function literal(mixed $value): Literal
    {
        if ($value instanceof \DateTimeInterface) {
            return new Literal($value->format(DATE_ATOM), null, 'xsd:dateTime');
        }

        if (is_int($value)) {
            return new Literal((string) $value, null, 'xsd:integer');
        }

        if (is_bool($value)) {
            return new Literal($value ? 'true' : 'false', null, 'xsd:boolean');
        }

        return new Literal((string) $value);
    }
}
