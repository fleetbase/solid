<?php

namespace Fleetbase\Solid\Auth\Schemas;

/**
 * Solid's permissions, found by core's `fleetbase:create-permissions` under `Auth/Schemas`.
 *
 * Every user's pod is their own: what they browse, create and delete there is decided by their
 * WebID's access on the Solid server, not by Fleetbase. What Fleetbase decides is whether the
 * organization's records may leave it: `solid export pod`, and for each kind the Fleet-Ops list
 * permission (`fleet-ops list vehicle`...), so nobody exports records they could not list.
 * `solid see extension` (made for every schema) shows Solid in the console.
 */
class Solid
{
    /**
     * The permission schema Name.
     */
    public string $name = 'solid';

    /**
     * The permission schema Policy Name.
     */
    public string $policyName = 'Solid';

    /**
     * Guards these permissions should apply to.
     *
     * @var array<int, string>
     */
    public array $guards = ['sanctum'];

    /**
     * The permission schema resources.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $resources = [
        [
            'name'           => 'pod',
            'actions'        => ['export'],
            'remove_actions' => ['create', 'update', 'delete', 'view', 'list', 'see'],
        ],
    ];

    /**
     * Policies provided by this schema.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $policies = [
        [
            'name'        => 'SolidUser',
            'description' => 'Use Solid: sign in with a WebID and browse the pod.',
            'permissions' => [
                'see extension',
            ],
        ],
        [
            'name'        => 'SolidExporter',
            'description' => 'Use Solid and export the Fleet-Ops records one can list to one\'s pod.',
            'permissions' => [
                'see extension',
                'export pod',
            ],
        ],
    ];
}
