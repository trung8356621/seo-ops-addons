import React from 'react';
import { createRoot } from 'react-dom/client';
import { PlanningApp } from './planning/PlanningApp';

const root = document.getElementById('content-planning');

if (root) {
  let props = {};
  try { props = JSON.parse(root.dataset.props || '{}'); } catch (error) { console.warn('Invalid content-planning props', error); }
  createRoot(root).render(<PlanningApp urls={props} csrf={root.dataset.csrf || ''} />);
}
