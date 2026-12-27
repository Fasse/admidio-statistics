<?php

declare(strict_types=1);

use Admidio\ProfileFields\ValueObjects\ProfileFields;
use AdmidioPlugin\Statistics\Entity\Statistic;
use AdmidioPlugin\Statistics\Service\StatisticRepository;
use AdmidioPlugin\Statistics\Service\StatisticTemplates;

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

global $gDb;

// The legacy tables still have their old schema here. Their migration runs after this script.
if (!in_array('sta_overview', $gDb->getTableColumns(Statistic::table()), true)) {
    $gDb->initializeTableColumnProperties();
    return;
}

$repository = new StatisticRepository($gDb);
$organizationIds = $gDb->queryPrepared('SELECT org_id FROM ' . TBL_ORGANIZATIONS . ' ORDER BY org_id')
    ->fetchAll(PDO::FETCH_COLUMN);

$gDb->startTransaction();
try {
    foreach ($organizationIds as $organizationId) {
        $orgId = (int) $organizationId;
        // Serialize the check and seed if two installation requests overlap.
        $lockedOrgId = $gDb->queryPrepared(
            'SELECT org_id FROM ' . TBL_ORGANIZATIONS . ' WHERE org_id = ? FOR UPDATE',
            array($orgId)
        )->fetchColumn();
        if ($lockedOrgId === false || $repository->findAllForOrganization($orgId) !== array()) {
            continue;
        }

        $roleId = (int) $gDb->queryPrepared(
            'SELECT rol_id
               FROM ' . TBL_ROLES . '
         INNER JOIN ' . TBL_CATEGORIES . ' ON cat_id = rol_cat_id
              WHERE cat_org_id = ? AND rol_valid = true AND cat_name_intern <> ?
           ORDER BY CASE WHEN rol_name = ? THEN 0 WHEN rol_default_registration = true THEN 1 ELSE 2 END,
                    rol_id
              LIMIT 1',
            array($orgId, 'EVENTS', 'SYS_MEMBER')
        )->fetchColumn();
        if ($roleId === 0) {
            continue;
        }

        $profileFields = new ProfileFields($gDb, $orgId);
        foreach (StatisticTemplates::defaults($profileFields, $orgId, $roleId) as $definition) {
            $repository->save($definition);
        }
    }

    $gDb->endTransaction();
} catch (Throwable $exception) {
    $gDb->rollback();
    throw $exception;
}
