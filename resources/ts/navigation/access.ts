// Which role option a page belongs to. A page listed here is hidden from the
// menus, and not opened, for a role that does not have the option. The API
// refuses the same role on its own; this only keeps dead pages out of sight.
export const PAGE_FEATURE: Record<string, string> = {
  'topology': 'view.topology',
  'flows': 'view.flows',
  'reports': 'view.reports',
  'trace': 'view.trace',
  'mac-search': 'view.mac',
  'endpoint-watch': 'view.unknown',
  'rma': 'view.rma',
  'ipam': 'view.ipam',
  'isp-providers': 'view.providers',
  'anomalies': 'view.anomalies',
  'vulnerabilities': 'view.vulns',
  'syslog': 'view.syslog',
  'isp-tasks': 'isp_tasks',
}
