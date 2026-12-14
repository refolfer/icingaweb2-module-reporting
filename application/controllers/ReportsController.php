<?php

// SPDX-FileCopyrightText: 2019 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Icinga\Module\Reporting\Controllers;

use Icinga\Module\Icingadb\ProvidedHook\Reporting\HostSlaReport;
use Icinga\Module\Icingadb\ProvidedHook\Reporting\ServiceSlaReport;
use Icinga\Module\Reporting\Database;
use Icinga\Module\Reporting\Model\Report;
use Icinga\Module\Reporting\Restrictions;
use Icinga\Module\Reporting\Web\Controller;
use Icinga\Module\Reporting\Web\Forms\ReportForm;
use Icinga\Module\Reporting\Web\ReportsTimeframesAndTemplatesTabs;
use Icinga\Web\Notification;
use Icinga\Web\Url as IcingaUrl;
use ipl\Html\Html;
use ipl\Web\Url;
use ipl\Web\Widget\ButtonLink;

class ReportsController extends Controller
{
    use ReportsTimeframesAndTemplatesTabs;

    public function indexAction(): void
    {
        $this->assertPermission('reporting/reports');

        if ($this->params->get('page') !== 'list') {
            $this->tabs->add('Reporting', ['url' => 'reporting/reports']);
            $this->tabs->activate('Reporting');

            $this->addContent(Html::tag('div', ['class' => 'reporting-landing'], [
                Html::tag('a', [
                    'class' => 'reporting-landing-item',
                    'href'  => IcingaUrl::fromPath('reporting/reports', ['page' => 'list'])->getAbsoluteUrl()
                ], [
                    Html::tag('i', ['class' => 'icon-forward', 'aria-hidden' => 'true']),
                    Html::tag('span', ['class' => 'reporting-landing-label'], [
                        Html::tag('strong', $this->translate('Reports')),
                        Html::tag('small', $this->translate('Open reports'))
                    ])
                ])
            ]));
            return;
        }

        $this->createTabs()->activate('reports');

        $this->addControl(
            (new ButtonLink(
                $this->translate('New Report'),
                Url::fromPath('reporting/reports/new'),
                'plus'
            ))->openInModal()
        );

        $tableRows = [];

        $reports = Report::on(Database::get())
            ->withColumns(['report.timeframe.name']);
        $reportAccessFilter = Restrictions::getReportAccessFilter();
        if ($reportAccessFilter !== null) {
            $reports->filter($reportAccessFilter);
        }

        $sortControl = $this->createSortControl(
            $reports,
            [
                'name'   => $this->translate('Name'),
                'author' => $this->translate('Author'),
                'ctime'  => $this->translate('Created At'),
                'mtime'  => $this->translate('Modified At')
            ]
        );

        $this->addControl($sortControl);

        /** @var Report $report */
        foreach ($reports as $report) {
            $url = Url::fromPath('reporting/report', ['id' => $report->id])->getAbsoluteUrl('&');

            $tableRows[] = Html::tag('tr', ['href' => $url], [
                Html::tag('td', null, $report->name),
                Html::tag('td', null, $report->author),
                Html::tag('td', null, $report->timeframe->name),
                Html::tag('td', null, $report->ctime->format('Y-m-d H:i')),
                Html::tag('td', null, $report->mtime->format('Y-m-d H:i')),
            ]);
        }

        if (! empty($tableRows)) {
            $table = Html::tag(
                'table',
                ['class' => 'common-table table-row-selectable', 'data-base-target' => '_next'],
                [
                    Html::tag(
                        'thead',
                        null,
                        Html::tag(
                            'tr',
                            null,
                            [
                                Html::tag('th', null, 'Name'),
                                Html::tag('th', null, 'Author'),
                                Html::tag('th', null, 'Timeframe'),
                                Html::tag('th', null, 'Date Created'),
                                Html::tag('th', null, 'Date Modified'),
                                Html::tag('th')
                            ]
                        )
                    ),
                    Html::tag('tbody', null, $tableRows)
                ]
            );

            $this->addContent($table);
        } else {
            $this->addContent(Html::tag('p', null, 'No reports available.'));
        }
    }

    public function newAction(): void
    {
        $this->assertPermission('reporting/reports');
        $this->addTitleTab($this->translate('New Report'));

        switch ($this->params->shift('report')) {
            case 'host':
                $class = HostSlaReport::class;
                break;
            case 'service':
                $class = ServiceSlaReport::class;
                break;
            default:
                $class = null;
                break;
        }

        $form = (new ReportForm(Database::get()))
            ->setAction((string) Url::fromRequest())
            ->setRenderCreateAndShowButton($class !== null)
            ->populate([
                'filter'    => $this->params->shift('filter'),
                'reportlet' => $class
            ])
            ->on(ReportForm::ON_SUCCESS, function (ReportForm $form) {
                Notification::success($this->translate('Created report successfully'));

                $pressedButton = $form->getPressedSubmitElement();
                if ($pressedButton && $pressedButton->getName() !== 'create_show') {
                    $this->closeModalAndRefreshRelatedView(Url::fromPath('reporting/reports'));
                } else {
                    $this->redirectNow(
                        Url::fromPath(
                            sprintf(
                                'reporting/reports#!%s',
                                Url::fromPath('reporting/report', ['id' => $form->getId()])->getAbsoluteUrl()
                            )
                        )
                    );
                }
            })
            ->handleRequest($this->getServerRequest());

        $this->addContent($form);
    }
}
