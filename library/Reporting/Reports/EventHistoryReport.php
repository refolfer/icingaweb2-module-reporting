<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Icinga\Module\Reporting\Reports;

use DateTimeImmutable;
use Icinga\Module\Reporting\Hook\ReportHook;
use Icinga\Module\Reporting\IcingadbDatabase;
use Icinga\Module\Reporting\ReportData;
use Icinga\Module\Reporting\ReportRow;
use Icinga\Module\Reporting\Restrictions;
use Icinga\Module\Reporting\Timerange;
use ipl\Html\Form;
use ipl\Html\Html;
use PDO;
use ipl\Validator\CallbackValidator;

use function ipl\I18n\t;

class EventHistoryReport extends ReportHook
{
    public function getName()
    {
        return t('Event History (Icinga DB)');
    }

    public function getDescription()
    {
        return t('State changes filtered by host groups, hosts, services and plugin output.');
    }

    public function initConfigForm(Form $form)
    {
        foreach ([
            'event_hostgroups' => [t('Host Groups'), t('Comma-separated host group names')],
            'event_hosts' => [t('Hosts'), t('Comma-separated host names')],
            'event_services' => [t('Services'), t('Comma-separated service names')],
            'event_output' => [t('Plugin Output'), t('Text contained in the plugin output')],
            'event_start' => [t('From'), t('Optional date and time: YYYY-MM-DD HH:MM')],
            'event_end' => [t('To'), t('Optional date and time: YYYY-MM-DD HH:MM')]
        ] as $name => $labels) {
            $options = [
                'label' => $labels[0],
                'description' => $labels[1]
            ];
            if ($name === 'event_start' || $name === 'event_end') {
                $options['type'] = 'datetime-local';
                $options['validators'] = ['Callback' => function ($value, CallbackValidator $validator) {
                    if ($value === null || trim($value) === '') {
                        return true;
                    }
                    if ($this->parseDate((string) $value) !== null) {
                        return true;
                    }
                    $validator->addMessage(t('Use the format YYYY-MM-DD HH:MM'));
                    return false;
                }];
            }
            $form->addElement('text', $name, $options);
        }

        foreach (['event_hosts' => 'host', 'event_services' => 'service'] as $field => $table) {
            $listId = 'reporting-' . $field;
            $element = $form->getElement($field);
            $element->getAttributes()->set('list', $listId);
        }

        $form->addElement('select', 'event_state', [
            'label' => t('State'),
            'options' => [
                'all' => t('All states'),
                'ok' => t('OK / Up'),
                'warning' => t('Warning'),
                'critical' => t('Critical / Down'),
                'unknown' => t('Unknown / Unreachable')
            ]
        ]);

        $form->addElement('select', 'event_sort', [
            'label' => t('Sort by'),
            'options' => [
                'time_desc' => t('Occurrence time (newest first)'),
                'time_asc' => t('Occurrence time (oldest first)'),
                'host' => t('Host name'),
                'service' => t('Service name'),
                'state' => t('State')
            ]
        ]);

        $form->addElement('select', 'breakdown', [
            'label' => t('Breakdown'),
            'options' => [
                'none' => t('None'),
                'hour' => t('Hour'),
                'day' => t('Day'),
                'week' => t('Week'),
                'month' => t('Month')
            ]
        ]);
    }

    public function addAutocompleteOptions(Form $form): void
    {
        foreach (['event_hosts' => 'host', 'event_services' => 'service'] as $field => $table) {
            $listId = 'reporting-' . $field;
            $options = [];
            $params = [];
            $restriction = $this->getRestrictionSql($params);
            foreach (IcingadbDatabase::get()->prepexec(
                'SELECT DISTINCT ' . ($table === 'host' ? 'h.name' : 's.name')
                . ' FROM host h LEFT JOIN service s ON s.host_id = h.id'
                . ' WHERE ' . ($table === 'host' ? '1 = 1' : 's.id IS NOT NULL')
                . ($restriction === '' ? '' : ' AND ' . $restriction)
                . ' ORDER BY 1 LIMIT 1000',
                $params
            )->fetchAll(PDO::FETCH_COLUMN) as $name) {
                $options[] = Html::tag('option', ['value' => $name]);
            }
            $form->add(Html::tag('datalist', ['id' => $listId], $options));
        }
    }

    public function getData(Timerange $timerange, ?array $config = null)
    {
        $breakdown = $this->getBreakdown($config ?? []);
        $dimensions = [t('Host'), t('Service'), t('Occurred at')];
        if ($breakdown !== null) {
            $dimensions[] = $this->getBreakdownLabel($breakdown);
        }
        $rows = [];
        foreach ($this->fetchEvents($timerange, $config ?? []) as $event) {
            $rowDimensions = [$event['host'], $event['service'], $event['time']];
            if ($breakdown !== null) {
                $rowDimensions[] = $this->formatBreakdown($event['timestamp'], $breakdown);
            }
            $rows[] = (new ReportRow())
                ->setDimensions($rowDimensions)
                ->setValues([$event['state'], $event['output']]);
        }

        return (new ReportData())
            ->setDimensions($dimensions)
            ->setValues([t('State'), t('Plugin Output')])
            ->setRows($rows);
    }

    public function getHtml(Timerange $timerange, ?array $config = null)
    {
        $breakdown = $this->getBreakdown($config ?? []);
        $events = $this->fetchEvents($timerange, $config ?? []);
        if (! $events) {
            return Html::tag('p', ['class' => 'empty-state'], t('No matching events found.'));
        }

        $rows = [];
        foreach ($events as $event) {
            $cells = [
                Html::tag('td', null, $event['host']),
                Html::tag('td', null, $event['service']),
                Html::tag('td', null, $event['time'])
            ];
            if ($breakdown !== null) {
                $cells[] = Html::tag('td', null, $this->formatBreakdown($event['timestamp'], $breakdown));
            }
            $cells = array_merge($cells, [
                Html::tag('td', null, $event['state']),
                Html::tag('td', null, $event['output'])
            ]);
            $rows[] = Html::tag('tr', null, $cells);
        }

        $headers = [t('Host'), t('Service'), t('Occurred at')];
        if ($breakdown !== null) {
            $headers[] = $this->getBreakdownLabel($breakdown);
        }
        array_push($headers, t('State'), t('Plugin Output'));
        return Html::tag('table', ['class' => 'common-table'], [
            Html::tag('thead', null, Html::tag('tr', null, array_map(function ($label) {
                return Html::tag('th', null, $label);
            }, $headers))),
            Html::tag('tbody', null, $rows)
        ]);
    }

    private function fetchEvents(Timerange $timerange, array $config): array
    {
        $start = $timerange->getStart()->getTimestamp();
        $end = $timerange->getEnd()->getTimestamp();
        foreach (['event_start' => 'start', 'event_end' => 'end'] as $field => $bound) {
            if (! empty($config[$field])) {
                $date = $this->parseDate(trim($config[$field]));
                if ($date === null) {
                    throw new \InvalidArgumentException(sprintf(t('Invalid date and time: %s'), $config[$field]));
                }
                if ($bound === 'start') {
                    $start = max($start, $date->getTimestamp());
                } else {
                    $end = min($end, $date->getTimestamp());
                }
            }
        }
        if ($end < $start) {
            return [];
        }

        $where = ['sh.event_time >= ?', 'sh.event_time <= ?', "hi.event_type = 'state_change'"];
        $params = [$start * 1000, $end * 1000];
        $restriction = $this->getRestrictionSql($params, $config['filter'] ?? null);
        if ($restriction !== '') {
            $where[] = $restriction;
        }
        foreach (['event_hosts' => 'h.name', 'event_services' => 's.name'] as $field => $column) {
            $names = $this->names($config[$field] ?? '');
            if ($names) {
                $where[] = $column . ' IN (' . implode(', ', array_fill(0, count($names), '?')) . ')';
                array_push($params, ...$names);
            }
        }
        $groups = $this->names($config['event_hostgroups'] ?? '');
        if ($groups) {
            $where[] = 'EXISTS (SELECT 1 FROM hostgroup_member hm'
                . ' INNER JOIN hostgroup hg ON hg.id = hm.hostgroup_id'
                . ' WHERE hm.host_id = h.id AND hg.name IN ('
                . implode(', ', array_fill(0, count($groups), '?')) . '))';
            array_push($params, ...$groups);
        }
        if (! empty($config['event_output'])) {
            $where[] = '(LOWER(sh.output) LIKE ? ESCAPE \'!\' OR LOWER(sh.long_output) LIKE ? ESCAPE \'!\')';
            $needle = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($config['event_output'])) . '%';
            $params[] = $needle;
            $params[] = $needle;
        }
        $state = $config['event_state'] ?? 'all';
        if ($state !== 'all') {
            $stateNumber = ['ok' => 0, 'warning' => 1, 'critical' => 2, 'unknown' => 3][$state] ?? null;
            if ($stateNumber !== null) {
                if ($state === 'warning') {
                    $where[] = 'hi.object_type = ?';
                    $params[] = 'service';
                }
                if ($state === 'critical' || $state === 'unknown') {
                    $where[] = '((hi.object_type = \'host\' AND '
                        . '(CASE WHEN sh.state_type = \'soft\' THEN sh.soft_state ELSE sh.hard_state END) = ?)'
                        . ' OR (hi.object_type = \'service\' AND '
                        . '(CASE WHEN sh.state_type = \'soft\' THEN sh.soft_state ELSE sh.hard_state END) = ?))';
                    $params[] = $state === 'critical' ? 1 : 2;
                    $params[] = $stateNumber;
                } else {
                    $where[] = '(CASE WHEN sh.state_type = \'soft\' THEN sh.soft_state ELSE sh.hard_state END) = ?';
                    $params[] = $stateNumber;
                }
            }
        }

        $stateSql = '(CASE WHEN sh.state_type = \'soft\' THEN sh.soft_state ELSE sh.hard_state END)';
        $order = [
            'host' => 'h.name, s.name, sh.event_time DESC',
            'service' => 's.name, h.name, sh.event_time DESC',
            'time_asc' => 'sh.event_time ASC, h.name, s.name',
            'time_desc' => 'sh.event_time DESC, h.name, s.name',
            'state' => '(CASE WHEN hi.object_type = \'host\' AND ' . $stateSql
                . ' > 0 THEN ' . $stateSql . ' + 1 ELSE ' . $stateSql . ' END) DESC,'
                . ' h.name, s.name, sh.event_time DESC'
        ];
        $sort = $order[$config['event_sort'] ?? 'time_desc'] ?? $order['time_desc'];
        $sql = 'SELECT h.name AS host_name, s.name AS service_name, sh.event_time,'
            . ' sh.state_type, sh.soft_state, sh.hard_state, sh.output, sh.long_output, hi.object_type'
            . ' FROM history hi INNER JOIN state_history sh ON sh.id = hi.state_history_id'
            . ' INNER JOIN host h ON h.id = hi.host_id'
            . ' LEFT JOIN service s ON s.id = hi.service_id'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY ' . $sort . ' LIMIT 1000';

        $events = [];
        foreach (IcingadbDatabase::get()->prepexec($sql, $params)->fetchAll(PDO::FETCH_OBJ) as $row) {
            $states = $row->object_type === 'host'
                ? [t('Up'), t('Down'), t('Unreachable')]
                : [t('OK'), t('Warning'), t('Critical'), t('Unknown')];
            $state = $row->state_type === 'soft' ? (int) $row->soft_state : (int) $row->hard_state;
            $events[] = [
                'host' => (string) $row->host_name,
                'service' => (string) ($row->service_name ?? ''),
                'time' => date('Y-m-d H:i:s', (int) ($row->event_time / 1000)),
                'timestamp' => (int) ($row->event_time / 1000),
                'state' => $states[$state] ?? (string) $state,
                'output' => trim((string) $row->output . "\n" . (string) $row->long_output)
            ];
        }

        return $events;
    }

    private function names(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), 'strlen')));
    }

    private function getBreakdown(array $config): ?string
    {
        $breakdown = $config['breakdown'] ?? 'none';

        return in_array($breakdown, ['hour', 'day', 'week', 'month'], true) ? $breakdown : null;
    }

    private function getBreakdownLabel(string $breakdown): string
    {
        return [
            'hour' => t('Hour'),
            'day' => t('Day'),
            'week' => t('Week'),
            'month' => t('Month')
        ][$breakdown];
    }

    private function formatBreakdown(int $timestamp, string $breakdown): string
    {
        $format = [
            'hour' => 'Y-m-d H:00',
            'day' => 'Y-m-d',
            'week' => 'o-\\WW',
            'month' => 'Y-m'
        ][$breakdown];

        return date($format, $timestamp);
    }

    private function getRestrictionSql(array &$params, ?string $filter = null): string
    {
        if ($filter === null) {
            $restrictions = Restrictions::getObjectRestrictions();
            if (! $restrictions) {
                return '';
            }
            $filter = implode('|', array_map(function (string $restriction): string {
                return '(' . $restriction . ')';
            }, $restrictions));
        }
        if (trim($filter) === '') {
            return '';
        }

        $parser = new OutageReport();
        $host = $parser->parseObjectFilter($filter, 'host');
        $service = $parser->parseObjectFilter($filter, 'service');
        if ($host === null || $service === null) {
            return '1 = 0';
        }
        array_push($params, ...$host['params'], ...$service['params']);

        return '((s.id IS NULL AND ' . $host['sql'] . ') OR (s.id IS NOT NULL AND ' . $service['sql'] . '))';
    }

    private function parseDate(string $value): ?DateTimeImmutable
    {
        foreach (['!Y-m-d\TH:i:s', '!Y-m-d\TH:i', '!Y-m-d H:i'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            if ($date !== false && $date->format(substr($format, 1)) === $value) {
                return $date;
            }
        }

        return null;
    }
}
