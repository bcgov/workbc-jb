import { ArrowLeft, Pin, PinOff, Printer, Send } from 'lucide-react';
import { FormEvent, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { api, ApiError } from '../api';
import { Alert, Badge, Button, Card, EmptyState, Field, IconButton, PageHeader, Spinner, statusTone, useToast } from '../components/ui';
import { formatDateTime } from '../format';
import { useLoad } from '../hooks';

interface Header {
  id: string;
  firstName: string;
  lastName: string;
  accountStatus: string;
  accountStatusLabel: string;
}
interface HistoryData {
  header: Header;
  items: { activity: string; date: string; editor: string; byAdmin: boolean; from: string | null; to: string | null }[];
}
interface CommentData {
  header: Header;
  comments: { id: number; comment: string; dateCreated: string; madeBy: string; isPinned: boolean }[];
}

export function JobSeekerActivity() {
  const { id } = useParams();
  const toast = useToast();
  const history = useLoad(() => api.get<HistoryData>(`/api/job-seekers/${id}/history`), [id]);
  const comments = useLoad(() => api.get<CommentData>(`/api/job-seekers/${id}/comments`), [id]);
  const [text, setText] = useState('');
  const [error, setError] = useState<string | undefined>();
  const [saving, setSaving] = useState(false);

  const addComment = async (event: FormEvent) => {
    event.preventDefault();
    setSaving(true);
    setError(undefined);
    try {
      comments.setData(await api.post<CommentData>(`/api/job-seekers/${id}/comments`, { comment: text }));
      setText('');
      toast('success', 'Comment added');
    } catch (e) {
      setError(e instanceof ApiError ? (e.fieldErrors?.comment ?? e.message) : (e as Error).message);
    } finally {
      setSaving(false);
    }
  };

  const togglePin = async (commentId: number) => {
    try {
      await api.post(`/api/job-seekers/comments/${commentId}/toggle-pin`);
      comments.reload();
    } catch (e) {
      toast('error', (e as Error).message);
    }
  };

  /** Prints the comments alone: the rest of the page is hidden for the duration of the print dialog. */
  const printComments = () => {
    document.body.classList.add('print-comments');
    window.addEventListener('afterprint', () => document.body.classList.remove('print-comments'), { once: true });
    window.print();
  };

  const header = history.data?.header ?? comments.data?.header;
  const loadError = history.error ?? comments.error;
  if (loadError && !header) return <Alert kind="error">{loadError}</Alert>;
  if (!header) return <Spinner />;

  const name = `${header.firstName} ${header.lastName}`.trim() || 'Job seeker';
  const sorted = [...(comments.data?.comments ?? [])].sort((a, b) => Number(b.isPinned) - Number(a.isPinned));

  return (
    <>
      <PageHeader
        title={name}
        subtitle={
          <>
            <Link to="/job-seekers">
              <ArrowLeft size={14} aria-hidden /> Back to job seekers
            </Link>{' '}
            · <Badge tone={statusTone(header.accountStatus)}>{header.accountStatusLabel || header.accountStatus}</Badge>
          </>
        }
        actions={header.accountStatus !== 'Deleted' && <Link className="btn btn-secondary" to={`/job-seekers/${id}`}>Edit profile</Link>}
      />

      <div className="grid grid-2">
        <Card
          title="Comments"
          actions={
            <Button size="sm" icon={<Printer size={16} />} disabled={sorted.length === 0} onClick={printComments}>
              Print comments
            </Button>
          }
        >
          <form onSubmit={addComment} className="comment-form">
            <Field label="Add a comment" error={error}>
              <textarea rows={3} value={text} onChange={(e) => setText(e.target.value)} />
            </Field>
            <div className="form-actions">
              <Button type="submit" variant="primary" busy={saving} disabled={!text.trim()} icon={<Send size={16} />}>
                Add comment
              </Button>
            </div>
          </form>
          {comments.loading && !comments.data ? (
            <Spinner />
          ) : sorted.length === 0 ? (
            <EmptyState>No comments yet.</EmptyState>
          ) : (
            sorted.map((c) => (
              <div key={c.id} className={`comment ${c.isPinned ? 'pinned' : ''}`}>
                <div className="comment-meta">
                  <span>
                    {c.madeBy} · {formatDateTime(c.dateCreated)}
                    {c.isPinned && ' · Pinned'}
                  </span>
                  <IconButton label={c.isPinned ? 'Unpin comment' : 'Pin comment'} onClick={() => togglePin(c.id)}>
                    {c.isPinned ? <PinOff size={15} /> : <Pin size={15} />}
                  </IconButton>
                </div>
                <div style={{ whiteSpace: 'pre-wrap' }}>{c.comment}</div>
              </div>
            ))
          )}
        </Card>

        <Card title="Account history" className="history-card">
          {history.loading && !history.data ? (
            <Spinner />
          ) : !history.data || history.data.items.length === 0 ? (
            <EmptyState>No recorded activity.</EmptyState>
          ) : (
            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Date</th>
                    <th>Activity</th>
                    <th>From</th>
                    <th>To</th>
                    <th>Changed by</th>
                  </tr>
                </thead>
                <tbody>
                  {history.data.items.map((item, i) => (
                    <tr key={i}>
                      <td style={{ whiteSpace: 'nowrap' }}>{formatDateTime(item.date)}</td>
                      <td>{item.activity}</td>
                      <td>{item.from ?? ''}</td>
                      <td>{item.to ?? ''}</td>
                      <td>
                        {item.editor} {item.byAdmin && <Badge tone="blue">Admin</Badge>}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Card>
      </div>
    </>
  );
}
