<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Tools;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Model\AssetModel;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\SubmissionRepository;
use Mautic\FormBundle\Model\FormModel;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Entity\TagRepository;
use Mautic\McpBundle\Service\EntityLister;
use Mautic\McpBundle\Service\McpUserContext;
use Mautic\PageBundle\Entity\Page;
use Mautic\PageBundle\Model\PageModel;
use Mautic\ReportBundle\Entity\Report;
use Mautic\ReportBundle\Model\ReportModel;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Server\RequestContext;
use Symfony\Component\Form\FormFactoryInterface;

/**
 * Forms and their answers, landing pages, assets, reports and tags (read only).
 */
class ContentTools
{
    public function __construct(
        private readonly McpUserContext $auth,
        private readonly EntityLister $lister,
        private readonly FormModel $forms,
        private readonly SubmissionRepository $submissions,
        private readonly PageModel $pages,
        private readonly AssetModel $assets,
        private readonly ReportModel $reports,
        private readonly TagRepository $tags,
        private readonly FormFactoryInterface $formFactory,
    ) {
    }

    /**
     * List forms, e.g. contact or booking requests.
     *
     * @param string $search Search term or Mautic search expression
     *
     * @return array<string, mixed>
     */
    public function listForms(RequestContext $context, string $search = '', #[Schema(minimum: 1, maximum: 100)] int $limit = 20, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $this->auth->require($context, ['form:forms:viewown', 'form:forms:viewother']);
        [$items, $total] = $this->lister->list($this->forms, 'form:forms', 'f', $search, $limit, $offset);
        // The list query returns the form together with its number of answers.
        $forms = array_map(static fn (array|Form $item): Form => is_array($item) ? $item[0] : $item, $items);

        return ['total' => $total, 'forms' => array_map(static fn (Form $form): array => [
            'id'        => $form->getId(),
            'name'      => $form->getName(),
            'published' => (bool) $form->getIsPublished(),
        ], $forms)];
    }

    /**
     * Get a form with its fields.
     *
     * @return array<string, mixed>
     */
    public function getForm(RequestContext $context, int $id): array
    {
        $form = $this->form($context, $id);

        return [
            'id'          => $form->getId(),
            'name'        => $form->getName(),
            'description' => $form->getDescription(),
            'published'   => (bool) $form->getIsPublished(),
            'fields'      => array_values(array_map(static fn (Field $field): array => [
                'alias'         => $field->getAlias(),
                'label'         => $field->getLabel(),
                'type'          => $field->getType(),
                'required'      => (bool) $field->isRequired(),
                'contact_field' => $field->getMappedField(),
            ], $form->getFields()->toArray())),
        ];
    }

    /**
     * The answers people sent with a form, newest first.
     *
     * @param int|null $contactId Only the answers of this contact
     *
     * @return array<string, mixed>
     */
    public function listFormSubmissions(RequestContext $context, int $formId, ?int $contactId = null, #[Schema(minimum: 1, maximum: 100)] int $limit = 20, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $form   = $this->form($context, $formId);
        $this->auth->require($context, 'lead:leads:viewother');
        $filter = null === $contactId ? [] : ['force' => [['column' => 's.lead_id', 'expr' => 'eq', 'value' => $contactId]]];
        $result = $this->submissions->getEntities([
            'form'            => $form,
            'start'           => $offset,
            'limit'           => $limit,
            'filter'          => $filter,
            'orderBy'         => 's.date_submitted',
            'orderByDir'      => 'DESC',
            'flatten_results' => true,
            'simpleResults'   => true,
            'withTotalCount'  => true,
        ]);

        return [
            'form'        => $form->getName(),
            'total'       => (int) ($result['count'] ?? 0),
            'submissions' => array_values(array_map(static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'date'       => $row['dateSubmitted'],
                'contact_id' => null === $row['leadId'] ? null : (int) $row['leadId'],
                'answers'    => $row['results'],
            ], $result['results'] ?? [])),
        ];
    }

    /**
     * List landing pages with their number of visits.
     *
     * @param string $search Search term or Mautic search expression
     *
     * @return array<string, mixed>
     */
    public function listPages(RequestContext $context, string $search = '', #[Schema(minimum: 1, maximum: 100)] int $limit = 20, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $this->auth->require($context, ['page:pages:viewown', 'page:pages:viewother']);
        [$items, $total] = $this->lister->list($this->pages, 'page:pages', 'p', $search, $limit, $offset);

        return ['total' => $total, 'pages' => array_map(fn (Page $page): array => [
            'id'            => $page->getId(),
            'title'         => $page->getTitle(),
            'language'      => $page->getLanguage(),
            'published'     => (bool) $page->getIsPublished(),
            'visits'        => (int) $page->getHits(),
            'unique_visits' => (int) $page->getUniqueHits(),
            'url'           => $this->pages->generateUrl($page),
        ], $items)];
    }

    /**
     * List assets (files offered for download) with their number of downloads.
     *
     * @param string $search Search term or Mautic search expression
     *
     * @return array<string, mixed>
     */
    public function listAssets(RequestContext $context, string $search = '', #[Schema(minimum: 1, maximum: 100)] int $limit = 20, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $this->auth->require($context, ['asset:assets:viewown', 'asset:assets:viewother']);
        [$items, $total] = $this->lister->list($this->assets, 'asset:assets', 'a', $search, $limit, $offset);

        return ['total' => $total, 'assets' => array_map(static fn (Asset $asset): array => [
            'id'        => $asset->getId(),
            'title'     => $asset->getTitle(),
            'published' => (bool) $asset->getIsPublished(),
            'downloads' => (int) $asset->getDownloadCount(),
        ], $items)];
    }

    /**
     * List the reports saved in Mautic. Run one with run_report.
     *
     * @param string $search Search term or Mautic search expression
     *
     * @return array<string, mixed>
     */
    public function listReports(RequestContext $context, string $search = '', #[Schema(minimum: 1, maximum: 100)] int $limit = 20, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $this->auth->require($context, ['report:reports:viewown', 'report:reports:viewother']);
        [$items, $total] = $this->lister->list($this->reports, 'report:reports', 'r', $search, $limit, $offset);

        return ['total' => $total, 'reports' => array_map(static fn (Report $report): array => [
            'id'          => $report->getId(),
            'name'        => $report->getName(),
            'description' => $report->getDescription(),
            'source'      => $report->getSource(),
            'columns'     => $report->getColumns(),
        ], $items)];
    }

    /**
     * Run a saved report and get its rows.
     *
     * @param string $dateFrom First day, e.g. 2026-12-01 (default: 30 days ago)
     * @param string $dateTo   Last day (default: today)
     *
     * @return array<string, mixed>
     */
    public function runReport(RequestContext $context, int $id, string $dateFrom = '', string $dateTo = '', #[Schema(minimum: 1)] int $page = 1, #[Schema(minimum: 1, maximum: 200)] int $limit = 50): array
    {
        $this->auth->user($context);
        $report = $this->reports->getEntity($id);
        if (!$report instanceof Report || !$report->getId()) {
            throw new ToolCallException(sprintf('Report %d not found.', $id));
        }
        $this->auth->requireEntityAccess($context, $report, 'report:reports', 'view');

        $data = $this->reports->getReportData($report, $this->formFactory, [
            'dateFrom'      => $this->day($dateFrom, '-30 days'),
            'dateTo'        => $this->day($dateTo, 'today'),
            'paginate'      => true,
            'reportPage'    => $page,
            'limit'         => $limit,
            'ignoreGraphData' => true,
        ]);

        return [
            'report' => $report->getName(),
            'total'  => (int) ($data['totalResults'] ?? 0),
            'page'   => $page,
            'rows'   => array_values($data['data'] ?? []),
        ];
    }

    /**
     * List contact tags in alphabetical order.
     *
     * @return array<string, mixed>
     */
    public function listTags(RequestContext $context, #[Schema(minimum: 1, maximum: 500)] int $limit = 100, #[Schema(minimum: 0)] int $offset = 0): array
    {
        $this->auth->require($context, ['lead:leads:viewown', 'lead:leads:viewother']);

        return [
            'total' => $this->tags->count([]),
            'tags'  => array_map(static fn (Tag $tag): string => (string) $tag->getTag(), $this->tags->findBy([], ['tag' => 'ASC'], $limit, $offset)),
        ];
    }

    private function form(RequestContext $context, int $id): Form
    {
        $this->auth->user($context);
        $form = $this->forms->getEntity($id);
        if (!$form instanceof Form || !$form->getId()) {
            throw new ToolCallException(sprintf('Form %d not found.', $id));
        }
        $this->auth->requireEntityAccess($context, $form, 'form:forms', 'view');

        return $form;
    }

    private function day(string $day, string $default): \DateTime
    {
        try {
            return new \DateTime('' === trim($day) ? $default : $day);
        } catch (\Exception) {
            throw new ToolCallException(sprintf('"%s" is not a date. Use e.g. 2026-12-01.', $day));
        }
    }
}
