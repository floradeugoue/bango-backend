<?php

namespace App\Enums\Admin;

enum AdminPermission: string
{
    case DashboardView = 'dashboard:view';
    case ModerationView = 'moderation:view';
    case ModerationAction = 'moderation:action';
    case SupportView = 'support:view';
    case SupportAction = 'support:action';
    case FinanceView = 'finance:view';
    case FinanceAction = 'finance:action';
    case VerificationView = 'verification:view';
    case VerificationAction = 'verification:action';
    case SearchTransverse = 'search:transverse';
    case NotificationsView = 'notifications:view';
    case ApprovalsView = 'approvals:view';
    case ApprovalsAction = 'approvals:action';
    case OperatorsManage = 'operators:manage';
    case RolesManage = 'roles:manage';
    case ModerationAssign = 'moderation:assign';
    case ModerationAppeals = 'moderation:appeals';
    case ModerationRules = 'moderation:rules';
    case ModerationExport = 'moderation:export';
    case CopyrightManage = 'copyright:manage';
    case TrendsManage = 'trends:manage';
    case KycView = 'kyc:view';
    case KycAction = 'kyc:action';
    case KycDocuments = 'kyc:documents';
    case KycEscalate = 'kyc:escalate';
    case ListingsView = 'listings:view';
    case ListingsReview = 'listings:review';
    case ListingsDuplicates = 'listings:duplicates';
    case ListingsCertify = 'listings:certify';
    case ListingsStatus = 'listings:status';
    case ListingsExport = 'listings:export';
    case FinanceReconcile = 'finance:reconcile';
    case FinanceRefund = 'finance:refund';
    case FinanceApprove = 'finance:approve';
    case FinancePayout = 'finance:payout';
    case FinanceCredits = 'finance:credits';
    case FinanceExport = 'finance:export';
    case BoostView = 'boost:view';
    case BoostManage = 'boost:manage';
    case BoostExport = 'boost:export';
    case SupportReply = 'support:reply';
    case SupportNotes = 'support:notes';
    case SupportAssign = 'support:assign';
    case SupportEscalate = 'support:escalate';
    case SupportResolve = 'support:resolve';
    case SupportTemplates = 'support:templates';
    case SupportHelp = 'support:help';
    case SupportExport = 'support:export';
    case AccountsView = 'accounts:view';
    case AccountsSanctions = 'accounts:sanctions';
    case AccountsBadges = 'accounts:badges';
    case AccountsSecurity = 'accounts:security';
    case AccountsGdprRequest = 'accounts:gdpr:request';
    case AccountsGdprApprove = 'accounts:gdpr:approve';
    case AccountsExport = 'accounts:export';
    case AuditView = 'audit:view';
    case AuditVerify = 'audit:verify';
    case AuditExport = 'audit:export';
    case RolesView = 'roles:view';
    case RolesRequest = 'roles:request';
    case RolesConfirm = 'roles:confirm';
    case SettingsPricing = 'settings:pricing';
    case SettingsThresholds = 'settings:thresholds';
    case SettingsOperators = 'settings:operators';
    case SettingsGeo = 'settings:geo';
    case SettingsInterests = 'settings:interests';
    case SettingsLegal = 'settings:legal';
    case SettingsMaintenance = 'settings:maintenance';
    case SettingsDelays = 'settings:delays';
    case StatsView = 'stats:view';
    case StatsRead = 'stats:read';
    case StatsReports = 'stats:reports';
    case StatsExport = 'stats:export';
    case StudioView = 'studio:view';
    case StudioManage = 'studio:manage';

    /**
     * @return array<string>
     */
    public static function all(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }

    /**
     * Retourne la matrice des permissions par défaut pour un rôle donné.
     *
     * @return array<string>
     */
    public static function defaultForRole(string $roleSlug): array
    {
        return match ($roleSlug) {
            'admin', 'direction' => self::all(),
            'moderation' => [
                self::DashboardView->value,
                self::ModerationView->value,
                self::ModerationAction->value,
                self::ModerationAssign->value,
                self::ModerationAppeals->value,
                self::ModerationExport->value,
                self::CopyrightManage->value,
                self::TrendsManage->value,
                self::SearchTransverse->value,
                self::NotificationsView->value,
                self::ApprovalsView->value,
            ],
            'support' => [
                self::DashboardView->value,
                self::SupportView->value,
                self::SupportAction->value,
                self::SupportReply->value,
                self::SupportNotes->value,
                self::SupportAssign->value,
                self::SupportEscalate->value,
                self::SupportResolve->value,
                self::SupportTemplates->value,
                self::SupportHelp->value,
                self::SupportExport->value,
                self::AccountsView->value,
                self::AccountsSanctions->value,
                self::AccountsBadges->value,
                self::AccountsSecurity->value,
                self::AccountsGdprRequest->value,
                self::AccountsExport->value,
                self::SearchTransverse->value,
                self::NotificationsView->value,
            ],
            'finance' => [
                self::DashboardView->value,
                self::FinanceView->value,
                self::FinanceAction->value,
                self::FinanceReconcile->value,
                self::FinanceRefund->value,
                self::FinanceApprove->value,
                self::FinancePayout->value,
                self::FinanceCredits->value,
                self::FinanceExport->value,
                self::BoostView->value,
                self::BoostManage->value,
                self::BoostExport->value,
                self::SearchTransverse->value,
                self::NotificationsView->value,
                self::ApprovalsView->value,
                self::ApprovalsAction->value,
            ],
            'verification' => [
                self::DashboardView->value,
                self::VerificationView->value,
                self::VerificationAction->value,
                self::KycView->value,
                self::KycAction->value,
                self::KycDocuments->value,
                self::KycEscalate->value,
                self::ListingsView->value,
                self::ListingsReview->value,
                self::ListingsDuplicates->value,
                self::ListingsCertify->value,
                self::ListingsStatus->value,
                self::ListingsExport->value,
                self::SearchTransverse->value,
                self::NotificationsView->value,
                self::ApprovalsView->value,
                self::ApprovalsAction->value,
            ],
            default => [],
        };
    }
}
