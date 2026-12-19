<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Role-Specific Sidebar Navigation Builders
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class WorkspaceNav
{
    /**
     * @param array<string, mixed> $authUser
     * @return array<string, array<int, array{key: string, label: string, href: string, icon: string}>>
     */
    public static function courtNav(array $authUser): array
    {
        $groups = [
            'Court Overview' => [
                ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => '/court/dashboard.php', 'icon' => '&#9638;'],
            ],
            'Court Administration' => [
                ['key' => 'sections', 'label' => 'Court Sections', 'href' => '/court/sections/index.php', 'icon' => '&#9635;'],
                ['key' => 'tables', 'label' => 'Physical Work Tables', 'href' => '/court/tables/index.php', 'icon' => '&#9707;'],
                ['key' => 'staff', 'label' => 'Staff Directory', 'href' => '/court/staff/index.php', 'icon' => '&#9823;'],
            ],
        ];

        if (AccessControl::hasPermission($authUser, 'USER_MANAGE_ACCOUNTS')) {
            $groups['Court Administration'][] = [
                'key' => 'assignments',
                'label' => 'Access Assignments',
                'href' => '/court/assignments.php',
                'icon' => '&#8644;',
            ];
        }

        if (AccessControl::hasPermission($authUser, 'AUDIT_VIEW_REPORTS')) {
            $groups['File Movement'] = [
                ['key' => 'mv_incoming', 'label' => 'Incoming Files', 'href' => '/movement/incoming.php', 'icon' => '&#8615;'],
                ['key' => 'mv_dispatched', 'label' => 'Dispatched Files', 'href' => '/movement/dispatched.php', 'icon' => '&#8613;'],
                ['key' => 'mv_history', 'label' => 'Movement History', 'href' => '/movement/history.php', 'icon' => '&#8644;'],
            ];
            $groups['Monitoring'] = [
                ['key' => 'hall_hearings', 'label' => 'Court Hearings', 'href' => '/hall/hearings.php', 'icon' => '&#9200;'],
                ['key' => 'hall_history', 'label' => 'Hearing History', 'href' => '/hall/history.php', 'icon' => '&#9776;'],
                ['key' => 'activity', 'label' => 'Court Activity', 'href' => '/court/activity/index.php', 'icon' => '&#9776;'],
            ];
        }

        return $groups;
    }

    /**
     * Build the File Movement / Section Operations navigation group dynamically.
     *
     * @param array<string, mixed> $authUser
     * @return array{title: string, items: array<int, array{key: string, label: string, href: string, icon: string}>}
     */
    private static function buildSectionMovementGroup(array $authUser, string $sectionTypeCode): array
    {
        $mvItems = [];

        if ($sectionTypeCode === 'SEALING') {
            if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')) {
                $mvItems[] = ['key' => 'mv_receive', 'label' => 'Receive', 'href' => '/movement/receive.php', 'icon' => '&#8601;'];
            }
            if ($sectionTypeCode === 'BENCH_CLERK' || $sectionTypeCode === 'COURT_HALL') {
            if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')) {
                $mvItems[] = ['key' => 'mv_receive', 'label' => 'Receive', 'href' => '/movement/receive.php', 'icon' => '&#8601;'];
            }
            if (AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH')) {
                $mvItems[] = ['key' => 'mv_dispatch', 'label' => 'Dispatch', 'href' => '/movement/dispatch.php', 'icon' => '&#8599;'];
            }
            $mvItems[] = ['key' => 'mv_incoming', 'label' => 'Incoming Files', 'href' => '/movement/incoming.php', 'icon' => '&#8615;'];
            $mvItems[] = ['key' => 'mv_dispatched', 'label' => 'Dispatched Files', 'href' => '/movement/dispatched.php', 'icon' => '&#8613;'];
            $mvItems[] = ['key' => 'mv_history', 'label' => 'Movement History', 'href' => '/movement/history.php', 'icon' => '&#8644;'];
            return ['title' => 'File Movement', 'items' => $mvItems];
        }

        if (AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH')) {
                $mvItems[] = ['key' => 'mv_dispatch', 'label' => 'Dispatch', 'href' => '/movement/dispatch.php', 'icon' => '&#8599;'];
            }
            $mvItems[] = ['key' => 'mv_incoming', 'label' => 'Incoming Files', 'href' => '/movement/incoming.php', 'icon' => '&#8615;'];
            $mvItems[] = ['key' => 'sealing_pending', 'label' => 'Pending Sealing', 'href' => '/sealing/pending.php', 'icon' => '&#9744;'];
            $mvItems[] = ['key' => 'sealing_sealed', 'label' => 'Sealed Bundles', 'href' => '/sealing/sealed.php', 'icon' => '&#9745;'];
            $mvItems[] = ['key' => 'mv_dispatched', 'label' => 'Dispatched Files', 'href' => '/movement/dispatched.php', 'icon' => '&#8613;'];
            $mvItems[] = ['key' => 'mv_history', 'label' => 'Movement History', 'href' => '/movement/history.php', 'icon' => '&#8644;'];
            return ['title' => 'Sealing & File Movement', 'items' => $mvItems];
        }

        if ($sectionTypeCode === 'SCRUTINY') {
            if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')) {
                $mvItems[] = ['key' => 'mv_receive', 'label' => 'Receive', 'href' => '/movement/receive.php', 'icon' => '&#8601;'];
            }
            if ($sectionTypeCode === 'BENCH_CLERK' || $sectionTypeCode === 'COURT_HALL') {
            if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')) {
                $mvItems[] = ['key' => 'mv_receive', 'label' => 'Receive', 'href' => '/movement/receive.php', 'icon' => '&#8601;'];
            }
            if (AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH')) {
                $mvItems[] = ['key' => 'mv_dispatch', 'label' => 'Dispatch', 'href' => '/movement/dispatch.php', 'icon' => '&#8599;'];
            }
            $mvItems[] = ['key' => 'mv_incoming', 'label' => 'Incoming Files', 'href' => '/movement/incoming.php', 'icon' => '&#8615;'];
            $mvItems[] = ['key' => 'mv_dispatched', 'label' => 'Dispatched Files', 'href' => '/movement/dispatched.php', 'icon' => '&#8613;'];
            $mvItems[] = ['key' => 'mv_history', 'label' => 'Movement History', 'href' => '/movement/history.php', 'icon' => '&#8644;'];
            return ['title' => 'File Movement', 'items' => $mvItems];
        }

        if (AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH')) {
                $mvItems[] = ['key' => 'mv_dispatch', 'label' => 'Dispatch', 'href' => '/movement/dispatch.php', 'icon' => '&#8599;'];
            }
            $mvItems[] = ['key' => 'mv_incoming', 'label' => 'Incoming Files', 'href' => '/movement/incoming.php', 'icon' => '&#8615;'];
            $mvItems[] = ['key' => 'scrutiny_pending', 'label' => 'Pending Scrutiny', 'href' => '/scrutiny/pending.php', 'icon' => '&#9744;'];
            $mvItems[] = ['key' => 'scrutiny_completed', 'label' => 'Completed Scrutiny', 'href' => '/scrutiny/completed.php', 'icon' => '&#9745;'];
            $mvItems[] = ['key' => 'mv_dispatched', 'label' => 'Dispatched Files', 'href' => '/movement/dispatched.php', 'icon' => '&#8613;'];
            $mvItems[] = ['key' => 'mv_history', 'label' => 'Movement History', 'href' => '/movement/history.php', 'icon' => '&#8644;'];
            return ['title' => 'Scrutiny & File Movement', 'items' => $mvItems];
        }

        if ($sectionTypeCode === 'BENCH_CLERK' || $sectionTypeCode === 'COURT_HALL') {
            if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')) {
                $mvItems[] = ['key' => 'mv_receive', 'label' => 'Receive', 'href' => '/movement/receive.php', 'icon' => '&#8601;'];
            }
            if (AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH')) {
                $mvItems[] = ['key' => 'mv_dispatch', 'label' => 'Dispatch', 'href' => '/movement/dispatch.php', 'icon' => '&#8599;'];
            }
            $mvItems[] = ['key' => 'mv_incoming', 'label' => 'Incoming Files', 'href' => '/movement/incoming.php', 'icon' => '&#8615;'];
            $mvItems[] = ['key' => 'mv_dispatched', 'label' => 'Dispatched Files', 'href' => '/movement/dispatched.php', 'icon' => '&#8613;'];
            $mvItems[] = ['key' => 'mv_history', 'label' => 'Movement History', 'href' => '/movement/history.php', 'icon' => '&#8644;'];
            return ['title' => 'File Movement', 'items' => $mvItems];
        }

        if (AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH')) {
            $mvItems[] = ['key' => 'mv_dispatch', 'label' => 'Dispatch', 'href' => '/movement/dispatch.php', 'icon' => '&#8599;'];
        }
        if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')) {
            $mvItems[] = ['key' => 'mv_receive', 'label' => 'Receive', 'href' => '/movement/receive.php', 'icon' => '&#8601;'];
        }
        $mvItems[] = ['key' => 'mv_incoming', 'label' => 'Incoming Files', 'href' => '/movement/incoming.php', 'icon' => '&#8615;'];
        $mvItems[] = ['key' => 'mv_dispatched', 'label' => 'Dispatched Files', 'href' => '/movement/dispatched.php', 'icon' => '&#8613;'];
        $mvItems[] = ['key' => 'mv_history', 'label' => 'Movement History', 'href' => '/movement/history.php', 'icon' => '&#8644;'];
        return ['title' => 'File Movement', 'items' => $mvItems];
    }

    /**
     * @param array<string, mixed> $authUser
     * @return array<string, array<int, array{key: string, label: string, href: string, icon: string}>>
     */
    public static function sectionNav(array $authUser): array
    {
        $typeCode = (string) ($authUser['active_assignment']['section_type_code'] ?? '');

        if ($typeCode === 'BENCH_CLERK') {
            $groups = [
                'Overview' => [
                    ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => '/section/dashboard.php', 'icon' => '&#9638;'],
                    ['key' => 'details', 'label' => 'My Section', 'href' => '/section/details.php', 'icon' => '&#9635;'],
                    ['key' => 'tables', 'label' => 'Physical Work Tables', 'href' => '/section/tables.php', 'icon' => '&#9707;'],
                    ['key' => 'staff', 'label' => 'Section Staff Directory', 'href' => '/section/staff.php', 'icon' => '&#9823;'],
                ],
                'Case Management' => [
                    ['key' => 'bench_cases', 'label' => 'My Cases', 'href' => '/bench/cases.php', 'icon' => '&#9776;'],
                    ['key' => 'bench_custody', 'label' => 'In My Custody', 'href' => '/bench/custody.php', 'icon' => '&#9745;'],
                    ['key' => 'bench_issues', 'label' => 'Temporary Issues', 'href' => '/bench/issues.php', 'icon' => '&#8644;'],
                ],
                'Court Hearings' => [
                    ['key' => 'hall_hearings', 'label' => 'Scheduled Hearings', 'href' => '/hall/hearings.php', 'icon' => '&#9200;'],
                    ['key' => 'hall_history', 'label' => 'Hearing History', 'href' => '/hall/history.php', 'icon' => '&#9776;'],
                ],
            ];
        } elseif ($typeCode === 'COURT_HALL') {
            $groups = [
                'Overview' => [
                    ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => '/section/dashboard.php', 'icon' => '&#9638;'],
                    ['key' => 'details', 'label' => 'My Section', 'href' => '/section/details.php', 'icon' => '&#9635;'],
                    ['key' => 'tables', 'label' => 'Physical Work Tables', 'href' => '/section/tables.php', 'icon' => '&#9707;'],
                    ['key' => 'staff', 'label' => 'Section Staff Directory', 'href' => '/section/staff.php', 'icon' => '&#9823;'],
                ],
                'Case Management' => [
                    ['key' => 'hall_custody', 'label' => 'Cases in Custody', 'href' => '/hall/custody.php', 'icon' => '&#9745;'],
                    ['key' => 'hall_hearings', 'label' => "Today's Hearings", 'href' => '/hall/hearings.php', 'icon' => '&#9200;'],
                    ['key' => 'hall_history', 'label' => 'Hearing History', 'href' => '/hall/history.php', 'icon' => '&#9776;'],
                ],
            ];
        } else {
            $groups = [
                'Section Workspace' => [
                    ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => '/section/dashboard.php', 'icon' => '&#9638;'],
                    ['key' => 'details', 'label' => 'My Section', 'href' => '/section/details.php', 'icon' => '&#9635;'],
                    ['key' => 'tables', 'label' => 'Physical Work Tables', 'href' => '/section/tables.php', 'icon' => '&#9707;'],
                    ['key' => 'staff', 'label' => 'Section Staff Directory', 'href' => '/section/staff.php', 'icon' => '&#9823;'],
                ],
            ];
        }

        $mvGroup = self::buildSectionMovementGroup($authUser, $typeCode);
        $groups[$mvGroup['title']] = $mvGroup['items'];

        if (AccessControl::hasPermission($authUser, 'AUDIT_VIEW_REPORTS')) {
            $groups['Monitoring'] = [
                ['key' => 'activity', 'label' => 'Section Activity', 'href' => '/section/activity.php', 'icon' => '&#9776;'],
            ];
        }

        return $groups;
    }

    /**
     * @param array<string, mixed> $authUser
     * @return array<string, array<int, array{key: string, label: string, href: string, icon: string}>>
     */
    public static function tableNav(array $authUser): array
    {
        $typeCode = (string) ($authUser['active_assignment']['section_type_code'] ?? '');

        if ($typeCode === 'BENCH_CLERK') {
            $groups = [
                'Overview' => [
                    ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => '/table/dashboard.php', 'icon' => '&#9638;'],
                    ['key' => 'details', 'label' => 'My Work Table', 'href' => '/table/details.php', 'icon' => '&#9707;'],
                    ['key' => 'assignment', 'label' => 'My Assignment', 'href' => '/table/assignment.php', 'icon' => '&#9823;'],
                ],
                'Case Management' => [
                    ['key' => 'bench_cases', 'label' => 'My Cases', 'href' => '/bench/cases.php', 'icon' => '&#9776;'],
                    ['key' => 'bench_custody', 'label' => 'In My Custody', 'href' => '/bench/custody.php', 'icon' => '&#9745;'],
                    ['key' => 'bench_issues', 'label' => 'Temporary Issues', 'href' => '/bench/issues.php', 'icon' => '&#8644;'],
                ],
                'Court Hearings' => [
                    ['key' => 'hall_hearings', 'label' => 'Scheduled Hearings', 'href' => '/hall/hearings.php', 'icon' => '&#9200;'],
                    ['key' => 'hall_history', 'label' => 'Hearing History', 'href' => '/hall/history.php', 'icon' => '&#9776;'],
                ],
            ];
        } elseif ($typeCode === 'COURT_HALL') {
            $groups = [
                'Overview' => [
                    ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => '/table/dashboard.php', 'icon' => '&#9638;'],
                    ['key' => 'details', 'label' => 'My Work Table', 'href' => '/table/details.php', 'icon' => '&#9707;'],
                    ['key' => 'assignment', 'label' => 'My Assignment', 'href' => '/table/assignment.php', 'icon' => '&#9823;'],
                ],
                'Case Management' => [
                    ['key' => 'hall_custody', 'label' => 'Cases in Custody', 'href' => '/hall/custody.php', 'icon' => '&#9745;'],
                    ['key' => 'hall_hearings', 'label' => "Today's Hearings", 'href' => '/hall/hearings.php', 'icon' => '&#9200;'],
                    ['key' => 'hall_history', 'label' => 'Hearing History', 'href' => '/hall/history.php', 'icon' => '&#9776;'],
                ],
            ];
        } else {
            $groups = [
                'Work Table Workspace' => [
                    ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => '/table/dashboard.php', 'icon' => '&#9638;'],
                    ['key' => 'details', 'label' => 'My Work Table', 'href' => '/table/details.php', 'icon' => '&#9707;'],
                    ['key' => 'assignment', 'label' => 'My Assignment', 'href' => '/table/assignment.php', 'icon' => '&#9823;'],
                ],
            ];
        }

        $mvGroup = self::buildSectionMovementGroup($authUser, $typeCode);
        $groups[$mvGroup['title']] = $mvGroup['items'];

        if (AccessControl::hasPermission($authUser, 'AUDIT_VIEW_REPORTS')) {
            $groups['Monitoring'] = [
                ['key' => 'activity', 'label' => 'Table Activity', 'href' => '/table/activity.php', 'icon' => '&#9776;'],
            ];
        }

        return $groups;
    }

    /**
     * @param array<string, mixed> $authUser
     * @return array<string, array<int, array{key: string, label: string, href: string, icon: string}>>
     */
    public static function filingNav(array $authUser): array
    {
        $groups = [
            'Overview' => [
                ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => '/filing/dashboard.php', 'icon' => '&#9638;'],
                ['key' => 'overview', 'label' => 'Common Filing Overview', 'href' => '/filing/overview.php', 'icon' => '&#9993;'],
            ],
            'Case Management' => [
                ['key' => 'cases_create', 'label' => 'Register New Case', 'href' => '/filing/cases/create.php', 'icon' => '&#43;'],
                ['key' => 'cases', 'label' => 'Registered Cases', 'href' => '/filing/cases/index.php', 'icon' => '&#9776;'],
                ['key' => 'documents', 'label' => 'Document Index', 'href' => '/filing/documents/index.php', 'icon' => '&#9635;'],
            ],
            'Organisation' => [
                ['key' => 'courts', 'label' => 'Available Courts', 'href' => '/filing/courts.php', 'icon' => '&#9878;'],
                ['key' => 'assignment', 'label' => 'My Assignment', 'href' => '/filing/assignment.php', 'icon' => '&#9823;'],
            ],
        ];

        $mvItems = [];
        if ($sectionTypeCode === 'BENCH_CLERK' || $sectionTypeCode === 'COURT_HALL') {
            if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')) {
                $mvItems[] = ['key' => 'mv_receive', 'label' => 'Receive', 'href' => '/movement/receive.php', 'icon' => '&#8601;'];
            }
            if (AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH')) {
                $mvItems[] = ['key' => 'mv_dispatch', 'label' => 'Dispatch', 'href' => '/movement/dispatch.php', 'icon' => '&#8599;'];
            }
            $mvItems[] = ['key' => 'mv_incoming', 'label' => 'Incoming Files', 'href' => '/movement/incoming.php', 'icon' => '&#8615;'];
            $mvItems[] = ['key' => 'mv_dispatched', 'label' => 'Dispatched Files', 'href' => '/movement/dispatched.php', 'icon' => '&#8613;'];
            $mvItems[] = ['key' => 'mv_history', 'label' => 'Movement History', 'href' => '/movement/history.php', 'icon' => '&#8644;'];
            return ['title' => 'File Movement', 'items' => $mvItems];
        }

        if (AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH')) {
            $mvItems[] = ['key' => 'mv_dispatch', 'label' => 'Dispatch', 'href' => '/movement/dispatch.php', 'icon' => '&#8599;'];
        }
        if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')) {
            $mvItems[] = ['key' => 'mv_receive', 'label' => 'Receive', 'href' => '/movement/receive.php', 'icon' => '&#8601;'];
        }
        $mvItems[] = ['key' => 'mv_incoming', 'label' => 'Incoming Files', 'href' => '/movement/incoming.php', 'icon' => '&#8615;'];
        $mvItems[] = ['key' => 'mv_dispatched', 'label' => 'Dispatched Files', 'href' => '/movement/dispatched.php', 'icon' => '&#8613;'];
        $mvItems[] = ['key' => 'mv_history', 'label' => 'Movement History', 'href' => '/movement/history.php', 'icon' => '&#8644;'];
        $groups['File Movement'] = $mvItems;

        if (AccessControl::hasPermission($authUser, 'QR_ISSUE_AND_PRINT')) {
            $groups['QR Identity Management'] = [
                ['key' => 'qr_management', 'label' => 'QR Code Management', 'href' => '/filing/qr/index.php', 'icon' => '&#9638;'],
                ['key' => 'qr_history', 'label' => 'QR Print History', 'href' => '/filing/qr/history.php', 'icon' => '&#9113;'],
            ];
        }

        if (AccessControl::hasPermission($authUser, 'AUDIT_VIEW_REPORTS')) {
            $groups['Common Filing Audit'] = [
                ['key' => 'activity', 'label' => 'Common Filing Activity', 'href' => '/filing/activity.php', 'icon' => '&#9776;'],
            ];
        }

        return $groups;
    }

    /**
     * Resolve sidebar navigation groups automatically for the user's single active role.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, array<int, array{key: string, label: string, href: string, icon: string}>>
     */
    public static function navForUser(array $authUser): array
    {
        $roleCode = (string) ($authUser['active_assignment']['role_code'] ?? '');
        return match ($roleCode) {
            'COURT_ADMIN'         => self::courtNav($authUser),
            'SECTION_STAFF'       => self::sectionNav($authUser),
            'TABLE_STAFF'         => self::tableNav($authUser),
            'COMMON_FILING_STAFF' => self::filingNav($authUser),
            default               => [],
        };
    }
}
