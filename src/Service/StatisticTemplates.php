<?php

declare(strict_types=1);

namespace AdmidioPlugin\Statistics\Service;

use Admidio\Infrastructure\Exception;
use Admidio\ProfileFields\ValueObjects\ProfileFields;
use AdmidioPlugin\Statistics\ValueObject\ColumnDefinition;
use AdmidioPlugin\Statistics\ValueObject\DateSeries;
use AdmidioPlugin\Statistics\ValueObject\RowDefinition;
use AdmidioPlugin\Statistics\ValueObject\StatisticDefinition;
use AdmidioPlugin\Statistics\ValueObject\StatisticFunction;
use AdmidioPlugin\Statistics\ValueObject\TableDefinition;

/**
 * The statistic templates offered in the editor and the two defaults used during installation.
 *
 * Profile fields are resolved by internal name so the definitions also work when field IDs differ
 * from those of a fresh Admidio installation.
 * @copyright 2004-2025 The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
final class StatisticTemplates
{
    /**
     * The age bands of the age statistic, as the condition the parser reads. The suffix stands for
     * years of age and ConditionParser accepts it in any language.
     *
     * @var array<string,string>
     */
    private const AGE_BANDS = array(
        '0-6' => '>=0j AND <=6j',
        '7-14' => '>=7j AND <=14j',
        '15-18' => '>=15j AND <=18j',
        '19-26' => '>=19j AND <=26j',
        '27-40' => '>=27j AND <=40j',
        '41-60' => '>=41j AND <=60j',
        '>= 61' => '>=61j'
    );

    /**
     * The profile fields the completeness statistic reports on, by internal name.
     *
     * @var array<string,string>
     */
    private const COMPLETENESS_FIELDS = array(
        'LAST_NAME' => 'SYS_LASTNAME',
        'FIRST_NAME' => 'SYS_FIRSTNAME',
        'ADDRESS' => 'SYS_ADDRESS',
        'POSTCODE' => 'SYS_POSTCODE',
        'CITY' => 'SYS_CITY',
        'COUNTRY' => 'SYS_COUNTRY',
        'PHONE' => 'SYS_PHONE'
    );

    /**
     * Build the two statistics that used to be installed by default.
     * @param ProfileFields $profileFields The profile field definitions of the target organization.
     * @param int $orgId The organization that will own the statistics.
     * @param int $standardRoleId The role whose members the statistics count.
     * @return list<StatisticDefinition> The defaults supported by the available profile fields.
     * @throws Exception
     */
    public static function defaults(ProfileFields $profileFields, int $orgId, int $standardRoleId): array
    {
        $age = self::ageStatistic($profileFields, $orgId, $standardRoleId);
        $completeness = self::completeness($profileFields, $orgId, $standardRoleId);

        return array_values(array_filter(array($age, $completeness)));
    }

    /**
     * Create the examples this installation can actually show.
     *
     * @param StatisticRepository $repository The repository that stores the examples.
     * @param int $orgId The organization that will own the examples.
     * @param int $standardRoleId The role the examples count, which the editor takes from the field
     *                            the administrator has chosen.
     * @return int How many examples were created.
     * @throws Exception
     */
    public static function create(StatisticRepository $repository, int $orgId, int $standardRoleId = 0): int
    {
        global $gProfileFields;

        /*
         * The role of the editor's form if one is chosen there, and otherwise the first role this
         * user may see. The examples are examples: they have to count something, and an administrator
         * can point them at another role afterwards. Version 3 wrote the number 2 into them.
         */
        if ($standardRoleId <= 0) {
            $standardRoleId = StatisticFormService::firstSelectableRoleId() ?? 0;
        }

        if ($standardRoleId <= 0) {
            throw new Exception('PLG_STATISTICS_NO_ROLE_AVAILABLE');
        }

        $created = 0;

        $examples = self::defaults($gProfileFields, $orgId, $standardRoleId);
        $examples[] = self::membershipDevelopment($orgId, $standardRoleId);

        foreach ($examples as $example) {
            if ($example === null) {
                continue;
            }

            $repository->save($example);
            $created++;
        }

        return $created;
    }

    /**
     * How many years the membership development looks back.
     */
    private const DEVELOPMENT_YEARS = 5;

    /**
     * The members of every role on the first of January of the last years and today: a row for each
     * role, one column that repeats every year and one for today. The rows and the repeating column
     * carry no label, so they are named after their role and their day - and next January the
     * statistic has its new column without being edited.
     *
     * @param int $orgId
     * @param int $standardRoleId
     * @return StatisticDefinition|null **null** when this user may see no role.
     * @throws Exception
     */
    private static function membershipDevelopment(int $orgId, int $standardRoleId): ?StatisticDefinition
    {
        global $gL10n;

        $rows = array();
        foreach (StatisticFormService::roleOptions(null) as $option) {
            $rows[] = new RowDefinition('', null, '', (int) $option[0]);
        }

        if ($rows === array()) {
            return null;
        }

        $firstYear = (int) date('Y') - self::DEVELOPMENT_YEARS + 1;
        $columns = array(
            new ColumnDefinition(
                '',
                null,
                '',
                StatisticFunction::COUNT,
                null,
                '',
                null,
                $firstYear . '-01-01',
                DateSeries::YEARLY,
                self::DEVELOPMENT_YEARS
            ),
            new ColumnDefinition($gL10n->get('PLG_STATISTICS_TODAY'))
        );

        $table = new TableDefinition('', null, $gL10n->get('SYS_ROLE'), $columns, $rows);

        return new StatisticDefinition(
            null,
            $orgId,
            $gL10n->get('PLG_STATISTICS_MEMBERSHIP_DEVELOPMENT'),
            $gL10n->get('PLG_STATISTICS_MEMBERSHIP_DEVELOPMENT'),
            '',
            $standardRoleId,
            array($table)
        );
    }

    /**
     * Members by age band and gender.
     *
     * @param ProfileFields $profileFields The profile field definitions of the target organization.
     * @param int $orgId The organization that will own the statistic.
     * @param int $standardRoleId The role whose members the statistic counts.
     * @return StatisticDefinition|null **null** when this installation has no birthday field, which
     *         is what the whole example is about.
     * @throws Exception
     */
    private static function ageStatistic(ProfileFields $profileFields, int $orgId, int $standardRoleId): ?StatisticDefinition
    {
        global $gL10n;

        $birthday = self::fieldId($profileFields, 'BIRTHDAY');
        if ($birthday === null) {
            return null;
        }

        $rows = array();
        foreach (self::AGE_BANDS as $label => $condition) {
            $rows[] = new RowDefinition($gL10n->get('PLG_STATISTICS_XY_YEARS', array($label)), $birthday, $condition);
        }
        $rows[] = new RowDefinition(
            $gL10n->get('PLG_STATISTICS_NO_INFORMATION'),
            $birthday,
            $gL10n->get('PLG_STATISTICS_MISSING')
        );

        $gender = self::fieldId($profileFields, 'GENDER');
        $columns = array();

        if ($gender !== null) {
            /*
             * The gender is a selection, so the condition names one of the entries it offers by its
             * label - which is how the evaluator looks a selection up.
             */
            foreach (array('SYS_MALE', 'SYS_FEMALE') as $genderLabel) {
                $columns[] = new ColumnDefinition(
                    $gL10n->get($genderLabel),
                    $gender,
                    $gL10n->get($genderLabel),
                    StatisticFunction::COUNT,
                    null,
                    StatisticFunction::SUM
                );
            }

            $columns[] = new ColumnDefinition(
                $gL10n->get('PLG_STATISTICS_NO_INFORMATION'),
                $gender,
                $gL10n->get('PLG_STATISTICS_MISSING'),
                StatisticFunction::COUNT,
                null,
                StatisticFunction::SUM
            );
        }

        $columns[] = new ColumnDefinition(
            $gL10n->get('PLG_STATISTICS_TOTAL'),
            null,
            '',
            StatisticFunction::COUNT,
            null,
            StatisticFunction::SUM
        );

        $table = new TableDefinition(
            $gL10n->get('PLG_STATISTICS_BY_AGE_GROUPS'),
            null,
            $gL10n->get('PLG_STATISTICS_AGE_GROUPS'),
            $columns,
            $rows
        );

        return new StatisticDefinition(
            null,
            $orgId,
            $gL10n->get('PLG_STATISTICS_AGE_STATISTICS'),
            $gL10n->get('PLG_STATISTICS_AGE_STATISTICS'),
            $gL10n->get('PLG_STATISTICS_YEAR') . ' ' . date('Y'),
            $standardRoleId,
            array($table)
        );
    }

    /**
     * How complete the profiles are: one table counting the fields that are filled in and one
     * counting the fields that are not.
     *
     * @param ProfileFields $profileFields The profile field definitions of the target organization.
     * @param int $orgId The organization that will own the statistic.
     * @param int $standardRoleId The role whose members the statistic counts.
     * @return StatisticDefinition|null **null** when none of the fields it reports on exists here.
     * @throws Exception
     */
    private static function completeness(ProfileFields $profileFields, int $orgId, int $standardRoleId): ?StatisticDefinition
    {
        global $gL10n;

        $available = self::completenessTable(
            $profileFields,
            $gL10n->get('PLG_STATISTICS_AFTER_COMPLETENESS'),
            $gL10n->get('PLG_STATISTICS_AVAILABLE')
        );
        $missing = self::completenessTable(
            $profileFields,
            $gL10n->get('PLG_STATISTICS_AFTER_MISSING_INFORMATIONS'),
            $gL10n->get('PLG_STATISTICS_MISSING')
        );

        if ($available === null || $missing === null) {
            return null;
        }

        return new StatisticDefinition(
            null,
            $orgId,
            $gL10n->get('PLG_STATISTICS_PROFILE_COMPLETENESS'),
            $gL10n->get('PLG_STATISTICS_COMPLETENESS_OF_PROFILE'),
            '',
            $standardRoleId,
            array($available, $missing)
        );
    }

    /**
     * Build one table that counts members with or without a value in each profile field.
     * @param ProfileFields $profileFields The profile field definitions of the target organization.
     * @param string $title The translated table heading.
     * @param string $condition The keyword that asks whether the field has a value.
     * @return TableDefinition|null **null** when none of the fields exists here.
     * @throws Exception
     */
    private static function completenessTable(ProfileFields $profileFields, string $title, string $condition): ?TableDefinition
    {
        global $gL10n;

        $rows = array();
        foreach (self::COMPLETENESS_FIELDS as $nameIntern => $label) {
            $fieldId = self::fieldId($profileFields, $nameIntern);
            if ($fieldId === null) {
                continue;
            }

            $rows[] = new RowDefinition($gL10n->get($label), $fieldId, $condition);
        }

        if ($rows === array()) {
            return null;
        }

        // The last row counts everybody, which is what the percentages above are a share of.
        $rows[] = new RowDefinition($gL10n->get('PLG_STATISTICS_POSSIBLE_INFORMATIONS'), null, '');

        $columns = array(
            new ColumnDefinition($gL10n->get('PLG_STATISTICS_NUMBER'), null, '', StatisticFunction::COUNT),
            new ColumnDefinition($gL10n->get('PLG_STATISTICS_PERCENT'), null, '', StatisticFunction::PERCENT)
        );

        return new TableDefinition($title, null, $gL10n->get('SYS_PROFILE_FIELD'), $columns, $rows);
    }

    /**
     * The id of a profile field, by the internal name that does not change when an administrator
     * renames or reorders the fields.
     *
     * @param ProfileFields $profileFields The profile field definitions of the target organization.
     * @param string $nameIntern The stable internal name of the field to resolve.
     * @return int|null **null** when this installation has no such field.
     */
    private static function fieldId(ProfileFields $profileFields, string $nameIntern): ?int
    {
        $id = (int) $profileFields->getProperty($nameIntern, 'usf_id');

        return $id > 0 ? $id : null;
    }
}
