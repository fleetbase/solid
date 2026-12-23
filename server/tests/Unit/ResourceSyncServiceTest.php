<?php

namespace Fleetbase\Solid\Tests\Unit;

use EasyRdf\Graph;
use Fleetbase\Solid\Services\PodService;
use Fleetbase\Solid\Services\ResourceSyncService;
use Fleetbase\Solid\Tests\Support\OidcTestCase;
use Illuminate\Database\Eloquent\Model;

/**
 * What an exported record looks like in the pod.
 */
class ResourceSyncServiceTest extends OidcTestCase
{
    public function testAnExportedRecordIsValidTurtleThatKeepsItsValuesExactly(): void
    {
        $contact = new class extends Model {
            protected $guarded = [];
        };
        $contact->forceFill([
            'public_id'  => 'contact_ab12',
            'name'       => "Ann \"The Courier\" O'Neil\nLine two",
            'type'       => 'C:\\depot',
            'email'      => 'ann@example.test',
            'phone'      => '+6591234567',
            'created_at' => null,
        ]);

        $documentUrl = 'http://solid.test/pod/contacts/contact_ab12.ttl';
        $turtle      = (new ResourceSyncService(new PodService()))->toTurtle('contacts', $contact, $documentUrl);

        $this->assertStringContainsString('@prefix fleetbase: <http://fleetbase.io/ns/> .', $turtle);

        // It parses, and reads back the same values.
        $graph   = new Graph();
        $graph->parse($turtle, 'turtle', $documentUrl);
        $subject = $graph->resource('http://fleetbase.io/ns/contacts/contact_ab12');

        $this->assertSame('http://fleetbase.io/ns/Contact', $subject->getResource('rdf:type')?->getUri());
        $this->assertSame("Ann \"The Courier\" O'Neil\nLine two", (string) $subject->get('<http://fleetbase.io/ns/name>'));
        // A backslash is escaped in the document. (EasyRdf's own parser does not unescape it
        // again, so this is checked on the text; the pod's parser reads it back as one.)
        $this->assertStringContainsString('"C:\\\\depot"', $turtle);
        $this->assertSame('contact_ab12', (string) $subject->get('<http://fleetbase.io/ns/id>'));

        // A phone number is a string, never an xsd:integer.
        $phone = $subject->getLiteral('<http://fleetbase.io/ns/phone>');
        $this->assertSame('+6591234567', $phone->getValue());
        $this->assertNull($phone->getDatatypeUri());
    }

    public function testEveryExportableTypeHasAModel(): void
    {
        foreach (ResourceSyncService::RESOURCE_TYPES as $type => [$model, $class, $label]) {
            $this->assertTrue(class_exists($model), "{$type} model {$model}");
            $this->assertNotSame('', $class);
            $this->assertNotSame('', $label);
        }
    }

    public function testOnlyTheTypesAUserMayListCanBeExported(): void
    {
        $granted = fn (array $permissions) => fn (string $permission) => in_array($permission, $permissions, true);

        // A system administrator exports everything, whatever their policies say.
        $this->assertSame(['vehicles', 'drivers', 'contacts', 'orders'], ResourceSyncService::permittedTypes($granted([]), true));

        // Without the Solid export permission, nothing, even with every list permission.
        $this->assertSame([], ResourceSyncService::permittedTypes($granted(array_values(ResourceSyncService::LIST_PERMISSIONS)), false));

        // With it, only the kinds they can list.
        $this->assertSame(
            ['drivers', 'orders'],
            ResourceSyncService::permittedTypes($granted(['solid export pod', 'fleet-ops list driver', 'fleet-ops list order']), false)
        );
    }

    public function testEveryExportableTypeNeedsAListPermission(): void
    {
        $this->assertSame(array_keys(ResourceSyncService::RESOURCE_TYPES), array_keys(ResourceSyncService::LIST_PERMISSIONS));
    }
}
