<?php

declare(strict_types=1);

namespace Laraplate\MES\Enums;

use Laraplate\Core\Enums\Concerns\HasModuleTablesUtils;

enum MESTables: string
{
    use HasModuleTablesUtils;

    case WorkCenters = 'mes_work_centers';
    case WorkCenterCalendars = 'mes_work_center_calendars';
    case Boms = 'mes_boms';
    case BomLines = 'mes_bom_lines';
    case Routings = 'mes_routings';
    case RoutingOperations = 'mes_routing_operations';
    case ProductionOrders = 'mes_production_orders';
    case ProductionOrderOperations = 'mes_production_order_operations';
    case MaterialConsumptions = 'mes_material_consumptions';
    case LotNumbers = 'mes_lot_numbers';
    case LotSequences = 'mes_lot_sequences';
    case SerialNumbers = 'mes_serial_numbers';
    case LotLineages = 'mes_lot_lineages';
    case QualityPlans = 'mes_quality_plans';
    case QualityPlanCharacteristics = 'mes_quality_plan_characteristics';
    case QualityChecks = 'mes_quality_checks';
    case QualityCheckMeasurements = 'mes_quality_check_measurements';
    case NonConformances = 'mes_non_conformances';
    case Downtimes = 'mes_downtimes';
    case Shifts = 'mes_shifts';
    case ShiftInstances = 'mes_shift_instances';
    case OperatorLogs = 'mes_operator_logs';
    case MachineSources = 'mes_machine_sources';
    case MachineProfiles = 'mes_machine_profiles';
    case MachineDevices = 'mes_machine_devices';
    case MachineSignals = 'mes_machine_signals';
    case UnmappedSignals = 'mes_unmapped_signals';
    case MachineMessages = 'mes_machine_messages';
    case MachineIncidents = 'mes_machine_incidents';
    case SparkplugAliases = 'mes_sparkplug_aliases';
    case MachineStateIntervals = 'mes_machine_state_intervals';
    case MachineCounts = 'mes_machine_counts';
    case OperationQuantityAudits = 'mes_operation_quantity_audits';
    case UnattributedMeasurements = 'mes_machine_unattributed_measurements';
    case ProcessSamples = 'mes_process_samples';
    case ProcessAggregates = 'mes_process_aggregates';
    case ProcessDirtyBuckets = 'mes_process_dirty_buckets';
    case OperationProcessSummaries = 'mes_operation_process_summaries';
    case MachineAgentConfigs = 'mes_machine_agent_configs';
    case MachineAgentConfigReports = 'mes_machine_agent_config_reports';
}
