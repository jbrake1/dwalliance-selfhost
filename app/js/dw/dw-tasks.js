/* DW Alliance JS client add-on: tasks, teams, employees (refs #100).
 * Load after dw.js (global `dw`/`DW`): adds dw.tasks, dw.teams, dw.employees. Works without dw.js too:
 * DwTasks.client({ origin: 'https://app.dwalliance.com', session: 'SESSION_ID' }).
 * Every call is POST JSON {action, session, ...fields} to the module path, same as /notes and /note_files.
 */
(function (root) {
  'use strict';
  function rawPost(cfg, path, fields) {
    var body = Object.assign({}, fields || {});
    if (cfg.session && !body.session) body.session = cfg.session;
    return fetch((cfg.origin || '') + path, {
      method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
    }).then(function (r) { return r.json(); });
  }
  function crud(call, path, extra) {
    var r = {
      path: path,
      create: function (f, o) { return call(path, 'create', f, o); },
      read: function (id, o) { return call(path, 'read', typeof id === 'object' ? id : { id: id }, o); },
      update: function (id, patch, o) { return call(path, 'update', Object.assign({ id: id }, patch || {}), o); },
      delete: function (id, o) { return call(path, 'delete', typeof id === 'object' ? id : { id: id }, o); },
      search: function (f, o) { return call(path, 'search', f || {}, o); }
    };
    r.remove = r.delete;
    return Object.assign(r, extra || {});
  }
  function build(call) {
    var tasks = crud(call, '/tasks/', {
      /* Save a reviewed photo in one go: tasks = [{description, location, source_file_id, source_line, source_line_no, assign:[{person_id, team_id}]}] */
      createMany: function (list, o) { return call('/tasks/', 'create', { tasks: list }, o); },
      assignedTo: crud(call, '/tasks/assigned_to/'),
      tools: crud(call, '/tasks/tools/'),
      materials: crud(call, '/tasks/materials/'),
      done: crud(call, '/tasks/done/'),
      photo: {
        /* fileId = a /files id already uploaded. opts: {text, split_locations, auto_assign} */
        read: function (fileId, opts, o) { return call('/tasks/photo/', 'read', Object.assign({ file_id: fileId }, opts || {}), o); },
        image: function (taskId, o) { return call('/tasks/photo/', 'image', { task_id: taskId }, o); }
      },
      /* + picker: assign one person picked through a team (person must be a current member of teamId) */
      assign: function (taskId, personId, teamId, role, o) {
        return call('/tasks/assigned_to/', 'create', { task_id: taskId, person_id: personId, team_id: teamId, role_description: role }, o);
      }
    });
    var teams = crud(call, '/teams/', { members: crud(call, '/teams/members/') });
    var employees = crud(call, '/employees/', {
      people: function (q, o) { return call('/employees/', 'people', typeof q === 'object' ? q : { q: q }, o); },
      make: function (personId, o) { return call('/employees/', 'create', { person_id: personId }, o); }
    });
    return { tasks: tasks, teams: teams, employees: employees };
  }
  var DwTasks = {
    client: function (cfg) { cfg = cfg || {}; return build(function (path, action, f) { return rawPost(cfg, path, Object.assign({ action: action }, f || {})); }); },
    attach: function (dw) {
      if (!dw || typeof dw.call !== 'function') return null;
      var mods = build(function (path, action, f, o) { return dw.call(path, action, f, o); });
      dw.tasks = mods.tasks; dw.teams = mods.teams; dw.employees = mods.employees;
      return dw;
    }
  };
  if (typeof module === 'object' && module.exports) module.exports = DwTasks;
  if (root) {
    root.DwTasks = DwTasks;
    DwTasks.attach(root.dw && root.dw.__dwAlliance ? root.dw : root.DW);
  }
})(typeof window !== 'undefined' ? window : typeof globalThis !== 'undefined' ? globalThis : this);
