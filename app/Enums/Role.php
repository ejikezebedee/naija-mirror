<?php

namespace App\Enums;

/**
 * Newsroom roles (the owner's role matrix, Master plan § 10). Permissions are declared once here and
 * enforced through Gate abilities (see AppServiceProvider) and model policies. 'reader' has no access.
 *
 * Stored values of the original roles are unchanged ('author' is shown as "Journalist").
 */
enum Role: string
{
    case Owner = 'owner';
    case Administrator = 'administrator';
    case EditorInChief = 'editor_in_chief';
    case ManagingEditor = 'managing_editor';
    case Editor = 'editor';
    case SectionEditor = 'section_editor';
    case Author = 'author';
    case Correspondent = 'correspondent';
    case Contributor = 'contributor';
    case FactChecker = 'fact_checker';
    case LegalReviewer = 'legal_reviewer';
    case MultimediaProducer = 'multimedia_producer';
    case CommercialManager = 'commercial_manager';
    case FinanceManager = 'finance_manager';
    case Moderator = 'moderator';
    case Analyst = 'analyst';
    case TechnicalAdmin = 'technical_admin';
    case Reader = 'reader';
    /** The automated newsroom's system account (users.is_system): it never signs in and is never offered to people. */
    case AiDesk = 'ai_desk';
    /** A person at an advertising customer: the advertiser portal only (their own company's campaigns), never the newsroom. */
    case Advertiser = 'advertiser';
    // The shop's own people. They reach the shop screens and their own account, never the newsroom (EditorialAccess).
    case StoreManager = 'store_manager';
    case ProductManager = 'product_manager';
    case WarehouseManager = 'warehouse_manager';
    case ProductionManager = 'production_manager';
    case CustomerSupport = 'customer_support';
    /** Reads the orders without the buyers' names, and the audit log. Changes nothing. */
    case Auditor = 'auditor';
    /** A person at a supplier: only the orders sent to that supplier (App\Http\Middleware\EditorialAccess), nothing else of the shop. */
    case Supplier = 'supplier';
    // Newsroom colleagues for the readers' side.
    case MarketingManager = 'marketing_manager';
    case SeoManager = 'seo_manager';

    private const EDITORS = ['owner', 'administrator', 'editor_in_chief', 'managing_editor', 'editor'];

    /** @var array<string, list<string>> ability => roles */
    public const PERMISSIONS = [
        'newsroom.access' => ['owner', 'administrator', 'editor_in_chief', 'managing_editor', 'editor', 'section_editor', 'author',
            'correspondent', 'contributor', 'fact_checker', 'legal_reviewer', 'multimedia_producer', 'commercial_manager',
            'finance_manager', 'moderator', 'analyst', 'technical_admin', 'marketing_manager', 'seo_manager'],
        // Entry for people who work only in the shop: App\Http\Middleware\EditorialAccess lists the pages they reach.
        'shop.enter' => ['store_manager', 'product_manager', 'warehouse_manager', 'production_manager', 'customer_support', 'auditor'],
        'articles.library' => [...self::EDITORS, 'section_editor', 'fact_checker', 'legal_reviewer', 'multimedia_producer', 'analyst'],
        'articles.create' => [...self::EDITORS, 'section_editor', 'author', 'correspondent', 'contributor', 'multimedia_producer', 'ai_desk'],
        'articles.edit-any' => self::EDITORS,
        'articles.approve' => self::EDITORS,
        'articles.publish' => self::EDITORS,
        'articles.fact-check' => [...self::EDITORS, 'fact_checker'],
        'articles.verify-sources' => [...self::EDITORS, 'fact_checker'],
        'articles.live' => [...self::EDITORS, 'section_editor', 'author', 'correspondent', 'multimedia_producer'],
        'media.upload' => [...self::EDITORS, 'section_editor', 'author', 'correspondent', 'multimedia_producer', 'ai_desk'],
        'media.approve' => [...self::EDITORS, 'section_editor', 'multimedia_producer'],
        'taxonomy.manage' => self::EDITORS,
        'politics.manage' => self::EDITORS,
        'politics.verify' => [...self::EDITORS, 'fact_checker'],
        'analytics.view' => [...self::EDITORS, 'section_editor', 'analyst', 'commercial_manager', 'finance_manager', 'marketing_manager', 'seo_manager'],
        'seo.manage' => [...self::EDITORS, 'technical_admin', 'seo_manager'],
        'audit.view' => ['owner', 'administrator', 'technical_admin', 'auditor'],
        // How the site runs: failed and waiting jobs, wrong sign-ins and faults, in numbers only.
        'health.view' => ['owner', 'administrator', 'technical_admin'],
        'staff.manage' => ['owner', 'administrator'],
        'settings.manage' => ['owner', 'administrator'],
        'integrations.manage' => ['owner'],
        // The automated newsroom's system account: publish, correct and unpublish ONLY its own AI stories (checked in
        // ArticlePolicy and ArticleWorkflow); it holds no edit-any, approve or publish right over anyone else's story.
        'newsroom.ai_publish' => ['ai_desk'],
        // The same account adding a free-licence cover photo to one of its own live stories that has none (never
        // replacing an image; POST /api/newsroom/v1/stories/{id}/cover, App\Services\Newsroom\NewsroomCovers).
        'newsroom.ai_cover' => ['ai_desk'],
        // The owner's screen for the automated newsroom: switch, pause/resume, limits, tokens list, unpublishing.
        'newsroom.ai_manage' => ['owner', 'administrator'],
        // Newsletter subscribers (comments and ads have their own permissions below).
        'audience.manage' => [...self::EDITORS, 'marketing_manager'],
        // Reader comments: approve, reject, delete, reports and bans.
        'comments.moderate' => [...self::EDITORS, 'moderator'],
        // Closing and reopening the discussion under one article.
        'comments.close' => [...self::EDITORS, 'moderator'],
        // Composing and sending newsletter issues to subscribers.
        'newsletter.send' => [...self::EDITORS, 'marketing_manager'],
        // The shop: adding, changing, hiding and deleting products.
        'shop.manage' => ['owner', 'administrator', 'commercial_manager', 'store_manager', 'product_manager'],
        // Recalls and safety warnings: publishing one, and emailing everybody who bought the product.
        'shop.recalls' => ['owner', 'administrator', 'store_manager'],
        // The shop's orders: what was ordered and whether it was sent. Without the rights below, no buyer and no money.
        'shop.orders' => ['owner', 'administrator', 'store_manager', 'warehouse_manager', 'production_manager', 'customer_support', 'finance_manager', 'auditor'],
        // Buyers' names, addresses, phone numbers and email addresses.
        'shop.customers' => ['owner', 'administrator', 'store_manager', 'warehouse_manager', 'customer_support'],
        // What buyers paid.
        'shop.money' => ['owner', 'administrator', 'store_manager', 'finance_manager', 'customer_support', 'auditor'],
        // Marking a parcel as sent.
        'shop.send' => ['owner', 'administrator', 'store_manager', 'warehouse_manager'],
        // Asking for a refund, sending it up to the owner's limit, and writing one down that was made at the payment company.
        'shop.refund' => ['owner', 'administrator', 'store_manager', 'finance_manager'],
        // Buyers' returns and questions: accept, refuse, answer. What they wrote needs shop.customers too, and money shop.refund.
        'shop.care' => ['owner', 'administrator', 'store_manager', 'customer_support'],
        // Agreeing to somebody else's refund above the limit (App\Services\Shop\Payments\Refunds::whyNot).
        'shop.refund-approve' => ['owner', 'administrator'],
        // Setting that limit, and agreeing to every refund while there is none. Never given to one person.
        'shop.refund-rules' => ['owner'],
        // Counting, moving, receiving and correcting pieces.
        'shop.stock' => ['owner', 'administrator', 'commercial_manager', 'store_manager', 'product_manager', 'warehouse_manager'],
        // Suppliers, purchases and what they cost.
        'shop.purchases' => ['owner', 'administrator', 'store_manager', 'finance_manager'],
        // Saying yes to a supplier order and sending it: from then on it costs money.
        'shop.supply_approve' => ['owner', 'administrator', 'store_manager'],
        // Production jobs, the files for the printer and the quality checks.
        'shop.production' => ['owner', 'administrator', 'store_manager', 'production_manager'],
        // The shop's books: costs, profit, and what is owed. Then: typing costs, running the books and closing a month.
        'shop.books' => ['owner', 'administrator', 'finance_manager', 'auditor'],
        'shop.books-write' => ['owner', 'administrator', 'finance_manager'],
        // Receipts and invoices. They name the buyer, so this shows who bought to the people who do the accounts.
        'shop.papers' => ['owner', 'administrator', 'store_manager', 'finance_manager', 'customer_support'],
        // Suppliers' bank details.
        'shop.bank' => ['owner', 'finance_manager'],
        // A supplier's own page: what was sent to them, without buyers' email addresses and payments.
        'shop.supplier' => ['supplier'],
        // Delivery prices, the switches, terms and where order emails go.
        'shop.settings' => ['owner', 'administrator'],
        // Which reviews appear, and how promotions did. Rates and discounts stay with shop.settings.
        'shop.marketing' => ['owner', 'administrator', 'commercial_manager', 'store_manager', 'marketing_manager'],
        // Membership: prices, benefits, members, gifts and orders (readers' email addresses are shown there).
        'membership.manage' => ['owner', 'administrator'],
        'ads.manage' => ['owner', 'administrator', 'commercial_manager'],
        // Approving campaigns and adverts (another colleague when independent approval is on).
        'ads.approve' => ['owner', 'administrator', 'commercial_manager'],
        // Advertising invoice records.
        'ads.invoices' => ['owner', 'administrator', 'commercial_manager', 'finance_manager'],
        // Advertising revenue: delivered value, invoiced, paid and outstanding, by month and advertiser.
        'ads.revenue' => ['owner', 'administrator', 'commercial_manager', 'finance_manager'],
        // Advertisers' requests for sponsored articles: see and decline them. Turning one into a draft also needs
        // articles.create (ArticleWorkflow checks it), so an editor writes it and the normal editorial gates apply.
        'ads.sponsored' => [...self::EDITORS, 'commercial_manager'],
        // The advertiser portal (/advertiser): only their own company's campaigns, adverts, reports, invoices and
        // sponsored-article requests (App\Http\Middleware\AdvertiserAccess). Holds no newsroom permission.
        'advertisers.portal' => ['advertiser'],
        'enquiries.manage' => [...self::EDITORS, 'moderator'],
        // The Storytellers room: readers' own stories, with the senders' email addresses.
        'storytellers.manage' => self::EDITORS,
        // Desks, assignments for everyone, front-page choices and breaking news.
        'newsroom.manage' => self::EDITORS,
        // Executive dashboard: the organisation's KPIs on one page.
        'executive.view' => ['owner', 'administrator', 'editor_in_chief', 'managing_editor'],
        // Readers' accountability reports (moderation queue).
        'community.reports' => [...self::EDITORS, 'fact_checker', 'moderator'],
        // Data journalism: preparing datasets and charts, and publishing them.
        'datasets.manage' => [...self::EDITORS, 'section_editor', 'analyst', 'multimedia_producer'],
        'datasets.publish' => self::EDITORS,
        // Opening an investigation (seeing one needs membership of its team; the owner sees all).
        'investigations.create' => [...self::EDITORS, 'section_editor'],
        // Formal reader complaints and appeals.
        'complaints.manage' => [...self::EDITORS, 'legal_reviewer'],
        // Restricted legal register and the retention schedule.
        'legal.register' => ['owner', 'administrator', 'editor_in_chief', 'legal_reviewer'],
        // Legal sign-off on assignments of type "legal review".
        'legal.review' => ['owner', 'administrator', 'editor_in_chief', 'legal_reviewer'],
    ];

    /** @var array<string, string> rights that can be given to one person on top of their role (App\Models\StaffGrant) => what they are called */
    public const GRANTABLE = [
        'shop.manage' => 'Change products',
        'shop.orders' => 'See orders',
        'shop.customers' => 'See buyers and their addresses',
        'shop.money' => 'See what buyers paid',
        'shop.send' => 'Mark parcels as sent',
        'shop.refund' => 'Ask for refunds and write them down',
        'shop.refund-approve' => 'Agree to refunds above the limit',
        'shop.care' => 'Answer returns and questions of buyers',
        'shop.stock' => 'Change the stock',
        'shop.purchases' => 'See suppliers, purchases and costs',
        'shop.supply_approve' => 'Approve and send supplier orders',
        'shop.production' => 'Make and check products',
    ];

    /** Rights that need shop.orders as well. */
    public const ABOUT_ORDERS = ['shop.customers', 'shop.money', 'shop.send', 'shop.refund', 'shop.refund-approve', 'shop.care'];

    /**
     * Abilities a role holds only for stories in the sections of its desks (Master plan: "Scoped").
     * Checked through User::canAccessFor() with the story's section.
     *
     * @var array<string, list<string>>
     */
    public const DESK_SCOPED = [
        'articles.edit-any' => ['section_editor', 'multimedia_producer'],
        'articles.approve' => ['section_editor', 'multimedia_producer'],
        'articles.publish' => ['section_editor', 'multimedia_producer'],
        'newsroom.manage' => ['section_editor'],
    ];

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Platform owner',
            self::Administrator => 'Administrator',
            self::EditorInChief => 'Editor-in-Chief',
            self::ManagingEditor => 'Managing editor',
            self::Editor => 'Editor',
            self::SectionEditor => 'Section editor',
            self::Author => 'Journalist',
            self::Correspondent => 'Correspondent',
            self::Contributor => 'Contributor',
            self::FactChecker => 'Fact-checker',
            self::LegalReviewer => 'Legal reviewer',
            self::MultimediaProducer => 'Multimedia producer',
            self::CommercialManager => 'Commercial manager',
            self::FinanceManager => 'Finance manager',
            self::Moderator => 'Moderator',
            self::Analyst => 'Analyst',
            self::TechnicalAdmin => 'Technical administrator',
            self::Reader => 'No newsroom access',
            self::AiDesk => 'Automated newsroom (system)',
            self::Advertiser => 'Advertiser (portal only)',
            self::StoreManager => 'Store manager',
            self::ProductManager => 'Product manager',
            self::WarehouseManager => 'Warehouse manager',
            self::ProductionManager => 'Production manager',
            self::CustomerSupport => 'Customer support',
            self::Auditor => 'Auditor',
            self::Supplier => 'Supplier (own orders only)',
            self::MarketingManager => 'Marketing manager',
            self::SeoManager => 'SEO manager',
        };
    }

    /** One line for the staff screen: what the role may do. */
    public function summary(): string
    {
        return match ($this) {
            self::Owner => 'Everything, including integrations and money.',
            self::Administrator => 'Everything editorial plus staff and settings.',
            self::EditorInChief, self::ManagingEditor, self::Editor => 'Writes, reviews and publishes everything; runs desks, front page and breaking news.',
            self::SectionEditor => 'Writes; reviews and publishes stories in the sections of their desks; assigns work on those desks.',
            self::Author, self::Correspondent => 'Writes and submits stories for review; uploads images.',
            self::Contributor => 'Writes drafts and submits them for review.',
            self::FactChecker => 'Checks claims and sources; signs off fact checks.',
            self::LegalReviewer => 'Reads all stories and signs off legal reviews.',
            self::MultimediaProducer => 'Podcasts, video and images; publishes in the sections of their desks.',
            self::CommercialManager => 'Advertising placements and audience figures.',
            self::FinanceManager => 'Shop payments, refunds and purchases without buyers\' names, advertising money and audience figures.',
            self::Moderator => 'Reader comments and enquiries.',
            self::Analyst => 'Reads stories and audience figures.',
            self::TechnicalAdmin => 'SEO, redirects and the audit log.',
            self::Reader => 'No access to the newsroom.',
            self::AiDesk => 'Automated newsroom system account; publishes only its own checked stories; cannot sign in.',
            self::Advertiser => 'Their own company\'s campaigns, adverts, reports and invoices in the advertiser portal. No newsroom access.',
            self::StoreManager => 'Runs the shop: products, stock, purchases, orders, parcels and refunds. No newsroom.',
            self::ProductManager => 'Shop products and their stock only. No orders and no buyers.',
            self::WarehouseManager => 'Packs and sends: orders with addresses, without the money. Counts, moves and receives the stock.',
            self::ProductionManager => 'Makes and checks what was ordered, with the files for the printer. No buyers and no money.',
            self::CustomerSupport => 'Helps buyers: sees orders, addresses and payments, and sends receipts again.',
            self::Auditor => 'Reads shop payments without buyers\' names, and the audit log. Changes nothing.',
            self::Supplier => 'A person at a supplier. Sees only the orders you sent to that supplier. Choose the supplier on the Suppliers page.',
            self::MarketingManager => 'Newsletters, subscribers and audience figures.',
            self::SeoManager => 'Search engines, redirects and audience figures.',
        };
    }

    public function can(string $ability): bool
    {
        return in_array($this->value, self::PERMISSIONS[$ability] ?? [], true);
    }

    /** True when the role holds the ability only for its desks' sections. */
    public function canOnDesk(string $ability): bool
    {
        return in_array($this->value, self::DESK_SCOPED[$ability] ?? [], true);
    }

    /** False for the automated newsroom's system role, true for roles given to people. */
    public function isPerson(): bool
    {
        return $this !== self::AiDesk;
    }

    /** Someone who may be given stories, desks and investigations. Shop people are staff, but not of the newsroom. */
    public function isNewsroom(): bool
    {
        return $this->can('newsroom.access');
    }

    public function isStaff(): bool
    {
        return $this->can('newsroom.access') || $this->can('shop.enter');
    }

    /**
     * Roles a given role may assign to others on the staff screen. Only owners may create owners or administrators.
     * Advertisers are not staff: their accounts come only from an advertiser invitation (advertising manager).
     */
    public static function assignableBy(self $actor): array
    {
        return match ($actor) {
            self::Owner => array_values(array_filter(self::cases(), fn (self $r) => $r->isPerson() && $r !== self::Advertiser)),
            self::Administrator => array_values(array_filter(self::cases(), fn (self $r) => $r->isPerson() && ! in_array($r, [self::Owner, self::Administrator, self::Advertiser], true))),
            default => [],
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $role) => $role->value, self::cases());
    }
}
